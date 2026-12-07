<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Settings;
use App\Exception\ApiException;
use App\Exception\LabelRequired;
use App\Http\ApiResponse;
use App\Http\Body\LabelBody;
use App\Http\ListRequests;
use App\Http\PhpBodyLimit;
use App\Photo\PhotoStorage;
use App\RateLimit\RateLimitService;
use App\Security\RequiresWritableList;
use App\Store\ListRow;
use App\Store\Store;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\CleanCode\BooleanArgumentFlag;
use PHPMD\Rule\Design\CouplingBetweenObjects;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The photo routes of app/main.py: add_photo, put_thumb, rename_photo and
 * forget_photo.
 *
 * A controller names the body, the list, the exceptions and the response of
 * each of its routes, so it is coupled to all of them.
 */
#[SuppressWarnings(CouplingBetweenObjects::class)]
final readonly class PhotosController
{
    public function __construct(
        private Store $store,
        private PhotoStorage $photos,
        private ListRequests $lists,
        private RateLimitService $rates,
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Uploads a photo; the raw JPEG is the body. The photos bucket is counted
     * before the caption is checked, and the file is removed again when the
     * rows cannot be written.
     */
    #[RequiresWritableList]
    #[Route('/photos', name: 'photo_add', methods: ['POST'])]
    // `persist` is the query parameter of app/main.py (persist: bool = False), not a flag of this method.
    #[SuppressWarnings(BooleanArgumentFlag::class)]
    public function addPhoto(ListRow $writable_list, Request $request, bool $persist = false, string $text = '', ?string $author = null, ?string $note = null): ApiResponse
    {
        $listId = $writable_list->id;
        $this->rates->hitPhotos($listId);
        [$caption, $emoji] = $this->lists->resolveText($text);
        $this->lists->checkLength($caption);
        $note = $this->lists->cleanNote($note);
        if ($persist && $caption === '') {
            throw new LabelRequired();
        }

        $data = $this->readJpeg($request, Settings::MAX_IMAGE_BYTES);
        $now = $this->clock->now()->getTimestamp();
        $name = bin2hex(random_bytes(16)).'.jpg';
        $this->photos->write($this->photos->imagePath($listId, $name), $data);

        try {
            [$item, $revision, $limitReached] = $this->store->addPhoto(
                $listId,
                $caption,
                $emoji,
                $this->lists->normalizeAuthor($author),
                $name,
                $now,
                $persist,
                $this->settings->maxPersistentPhotos,
                $note,
            );
        } catch (\Throwable $e) {
            $this->photos->removePhotoFiles([[$listId, $name]]);
            throw $e;
        }

        return new ApiResponse(['created' => [$item], 'skipped' => 0, 'revision' => $revision, 'photo_limit_reached' => $limitReached]);
    }

    /**
     * Sets the thumbnail of a photo; the raw JPEG is the body. The thumbnail
     * is moved next to its image inside the transaction of Store::setThumb(), so
     * a failed move leaves neither a thumbnail nor the flag.
     */
    #[RequiresWritableList]
    #[Route('/photos/{photo_id}/thumb', name: 'photo_thumb_put', methods: ['PUT'])]
    public function putThumb(int $photo_id, ListRow $writable_list, Request $request): ApiResponse
    {
        $listId = $writable_list->id;
        $data = $this->readJpeg($request, Settings::MAX_THUMB_BYTES);
        $tmp = $this->photos->tempThumbPath($listId, bin2hex(random_bytes(16)).'.jpg');
        $this->photos->write($tmp, $data);

        try {
            [, $revision] = $this->store->setThumb($listId, $photo_id, fn (string $name) => $this->photos->replace($tmp, $this->photos->thumbPath($listId, $name)));
        } finally {
            $this->photos->remove($tmp);
        }

        return new ApiResponse(['ok' => true, 'revision' => $revision]);
    }

    /** Gives a remembered photo a new label (Python's `rename_photo`). */
    #[RequiresWritableList]
    #[Route('/photos/{photo_id}', name: 'photo_rename', methods: ['PATCH'])]
    public function renamePhoto(int $photo_id, ListRow $writable_list, LabelBody $body): ApiResponse
    {
        [$text, $emoji] = $this->lists->resolve($this->lists->label($body->label));
        [$photo, $revision] = $this->store->renamePhoto($writable_list->id, $photo_id, $text, $emoji);

        return new ApiResponse(['photo' => $photo, 'revision' => $revision]);
    }

    /** Stops remembering a photo (Python's `forget_photo`). */
    #[RequiresWritableList]
    #[Route('/photos/{photo_id}', name: 'photo_forget', methods: ['DELETE'])]
    public function forgetPhoto(int $photo_id, ListRow $writable_list): ApiResponse
    {
        $revision = $this->store->forgetPhoto($writable_list->id, $photo_id, $this->clock->now()->getTimestamp());

        return new ApiResponse(['ok' => true, 'revision' => $revision]);
    }

    /**
     * The raw JPEG body of a request (app/main.py read_jpeg). A declared length
     * over the limit is refused before the body is read, and so is a body over
     * PHP's `post_max_size`: PHP discards such a body before the application
     * reads it, where Python's read_jpeg measures it (app/main.py:234-251).
     */
    private function readJpeg(Request $request, int $limit): string
    {
        if (PhpBodyLimit::exceeds($request)) {
            throw ApiException::imageTooLarge();
        }

        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && ctype_digit($declared) && (int) $declared > $limit) {
            throw ApiException::imageTooLarge();
        }

        $data = $request->getContent();
        if (\strlen($data) > $limit) {
            throw ApiException::imageTooLarge();
        }
        if (!str_starts_with($data, "\xff\xd8\xff")) {
            throw ApiException::jpegExpected();
        }

        return $data;
    }
}
