<?php

declare(strict_types=1);

namespace App\Photo;

use App\Config\Settings;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The image files of the lists: their paths, writes and removals, as
 * app/store.py and app/main.py keep them. A list's images live in
 * {images}/{list_id}/, and the thumbnail of an image is {stem}.thumb.jpg next
 * to it.
 *
 * The class is the one facade for the file side of the photos: the cleanup
 * tests call four of its methods and the photo routes the rest, so the rule on
 * the number of public methods does not apply to it (it counts the constructor
 * as well).
 */
#[SuppressWarnings(TooManyPublicMethods::class)]
final readonly class PhotoStorage
{
    private const IMAGE_NAME = '/^[0-9a-f]{32}\.jpg$/D';
    private const THUMB_SUFFIX = '.thumb.jpg';
    private const TEMP_SUFFIX = '.tmp';

    public function __construct(
        private Settings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Checks that a name is that of an image file. Photo files are addressed by
     * their name, so the name has to be a generated one (Python's `_check_image_name`).
     *
     * @throws \ValueError when the name is not that of an image
     */
    public function checkImageName(string $name): void
    {
        if (!$this->isImageName($name)) {
            throw new \ValueError(sprintf("invalid image name: '%s'", $name));
        }
    }

    /**
     * The path of an image file (Python's `image_path`).
     *
     * @throws \ValueError when the name is not that of an image
     */
    public function imagePath(int $listId, string $name): string
    {
        $this->checkImageName($name);

        return $this->listDir($listId).'/'.$name;
    }

    /** The path of the thumbnail of an image (Python's `thumb_path`). */
    public function thumbPath(int $listId, string $name): string
    {
        return self::withSuffix($this->imagePath($listId, $name), self::THUMB_SUFFIX);
    }

    /** The path a thumbnail is written to before it is moved next to its image. */
    public function tempThumbPath(int $listId, string $name): string
    {
        return self::withSuffix($this->thumbPath($listId, $name), self::TEMP_SUFFIX);
    }

    /**
     * Writes an image to the path. The bytes go to a temporary file first,
     * which then replaces the path, so that a reader never gets half a file.
     *
     * @throws \RuntimeException when the file cannot be written or moved
     */
    public function write(string $path, string $bytes): void
    {
        $tmp = $path.self::TEMP_SUFFIX;
        self::makeDirectory(\dirname($path));
        [, $error] = self::attempt(static fn (): int|false => file_put_contents($tmp, $bytes));
        if ($error !== null) {
            throw self::couldNot('write', $tmp, $error);
        }

        try {
            $this->replace($tmp, $path);
        } catch (\RuntimeException $e) {
            $this->remove($tmp);

            throw $e;
        }
    }

    /**
     * Moves a file onto the path, over what is there (Python's os.replace).
     *
     * @throws \RuntimeException when the file cannot be moved
     */
    public function replace(string $from, string $to): void
    {
        [, $error] = self::attempt(static fn (): bool => rename($from, $to));
        if ($error !== null) {
            throw self::couldNot('move', $from, $error);
        }
    }

    /**
     * Copies the files of a photo into another list, under a new name
     * (Python's copy_photo in store.py `transfer_item`): the image and, when
     * it has one, the thumbnail.
     *
     * @throws \RuntimeException when a file cannot be read or written
     */
    public function copyPhoto(int $fromList, string $name, bool $hasThumb, int $toList, string $newName): void
    {
        self::makeDirectory(\dirname($this->imagePath($toList, $newName)));
        self::copyFile($this->imagePath($fromList, $name), $this->imagePath($toList, $newName));

        if ($hasThumb) {
            self::copyFile($this->thumbPath($fromList, $name), $this->thumbPath($toList, $newName));
        }
    }

    /**
     * Removes a file that may already be gone (Python's unlink(missing_ok=True)).
     *
     * @throws \RuntimeException when the file exists and cannot be removed
     */
    public function remove(string $path): void
    {
        [, $error] = self::attempt(static fn (): bool => unlink($path));
        if ($error !== null && \file_exists($path)) {
            throw self::couldNot('remove', $path, $error);
        }
    }

    /**
     * Removes the files of deleted photos (Python's `remove_photo_files`), after the
     * commit: a crash in between leaves a file without a row, never a row without a
     * file.
     *
     * A missing file is fine, a name that is not an image name is skipped, and a file
     * that cannot be removed is logged and left.
     *
     * @param list<array{int, string}> $photos the list id and name of each photo
     */
    public function removePhotoFiles(array $photos): void
    {
        foreach ($photos as [$listId, $name]) {
            if (!$this->isImageName($name)) {
                continue;
            }

            foreach ([$this->imagePath($listId, $name), $this->thumbPath($listId, $name)] as $path) {
                if (!is_file($path)) {
                    continue;
                }

                [, $error] = self::attempt(static fn (): bool => unlink($path));
                if ($error !== null) {
                    $this->logger->warning('could not remove image {name}', ['name' => basename($path)]);
                }
            }
        }
    }

    /**
     * Removes the image directories of the lists with all their content. What
     * cannot be removed is left alone (Python's shutil.rmtree(ignore_errors=True)).
     *
     * @param list<int> $listIds
     */
    public function removeListDirs(array $listIds): void
    {
        foreach ($listIds as $listId) {
            $dir = $this->listDir($listId);
            if (is_dir($dir)) {
                $this->removeDirectory($dir);
            }
        }
    }

    /**
     * Reads an image file and returns the response that sends it to the
     * client (app/main.py get_image): image/jpeg, image data that caches must
     * not keep, and the answers to a Range header that Starlette's
     * FileResponse gives (ImageResponse). A full image is at most
     * MAX_IMAGE_BYTES, so it fits in memory.
     *
     * @throws \RuntimeException when the file cannot be read
     */
    public function imageResponse(string $path, Request $request): Response
    {
        [$bytes, $error] = self::attempt(static fn (): string|false => file_get_contents($path));
        if ($error !== null || $bytes === false) {
            throw self::couldNot('read', $path, $error ?? 'empty result');
        }
        [$modifiedAt, $error] = self::attempt(static fn (): int|false => filemtime($path));
        if ($error !== null || $modifiedAt === false) {
            throw self::couldNot('read', $path, $error ?? 'no modification time');
        }

        return (new ImageResponse($bytes, $modifiedAt))->for($request);
    }

    private function listDir(int $listId): string
    {
        return rtrim($this->settings->imagesDir, '/').'/'.$listId;
    }

    /** @param non-empty-string $suffix */
    private static function withSuffix(string $path, string $suffix): string
    {
        return substr($path, 0, -\strlen('.jpg')).$suffix;
    }

    /** Whether a name is that of an image file (Python's `IMAGE_NAME_RE`). */
    private function isImageName(string $name): bool
    {
        return preg_match(self::IMAGE_NAME, $name) === 1;
    }

    private static function makeDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        [, $error] = self::attempt(static fn (): bool => mkdir($dir, 0777, true));
        // Another request may have created the directory in the meantime (exist_ok=True).
        if ($error !== null && !is_dir($dir)) {
            throw self::couldNot('create', $dir, $error);
        }
    }

    /**
     * Copies a file. A path that is not a file (gone, or a directory) cannot
     * be read, as Python's shutil.copyfile refuses it.
     *
     * @throws \RuntimeException when the file cannot be read or written
     */
    private static function copyFile(string $from, string $to): void
    {
        if (!is_file($from)) {
            throw self::couldNot('read', $from, is_dir($from) ? 'Is a directory' : 'No such file or directory');
        }

        [, $error] = self::attempt(static fn (): bool => copy($from, $to));
        if ($error !== null) {
            throw self::couldNot('write', $to, $error);
        }
    }

    private function removeDirectory(string $dir): void
    {
        [$names] = self::attempt(static fn (): array|false => scandir($dir));
        if ($names === false) {
            return;
        }

        foreach (array_diff($names, ['.', '..']) as $name) {
            $path = $dir.'/'.$name;
            if (!is_dir($path) || is_link($path)) {
                self::attempt(static fn (): bool => unlink($path));
                continue;
            }

            $this->removeDirectory($path);
        }

        self::attempt(static fn (): bool => rmdir($dir));
    }

    private static function couldNot(string $verb, string $path, string $error): \RuntimeException
    {
        return new \RuntimeException(sprintf('could not %s %s: %s', $verb, $path, $error));
    }

    /**
     * Runs a file operation and returns its result and the text of the PHP
     * error it raised, if any. A failed rename() or unlink() warns before it
     * returns false, where Python raises OSError. The warning is caught here so
     * that no error handler sees it: the caller throws or logs it, as Python
     * does with OSError.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return array{T, ?string}
     */
    private static function attempt(\Closure $operation): array
    {
        $message = null;
        // A failed call warns (E_WARNING). Its text goes back with the result, and the
        // caller throws or logs it, as Python does with OSError. Any other error is not
        // the call's and goes to PHP's usual handling.
        \set_error_handler(static function (int $level, string $text, string $file, int $line) use (&$message): bool {
            if ($level !== E_WARNING) {
                return false;
            }

            $message ??= sprintf('%s in %s:%d', $text, $file, $line);

            return true;
        });

        try {
            return [$operation(), $message];
        } finally {
            \restore_error_handler();
        }
    }
}
