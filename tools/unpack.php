<?php

declare(strict_types=1);

/*
 * Unpacks a release archive on the server and switches the installation to
 * it, or switches back to the previous release. The workflow uploads the
 * archive as release.zip into the project directory and a copy of this file
 * with the token hash and the archive checksum filled in
 * (tools/prepare-unpack.php) as public/unpack-<random>.php, then calls the
 * copy over HTTPS:
 *
 *   POST {"token": "<deployment token>", "mode": "deploy" | "rollback"}
 *
 * The script needs nothing but PHP: no autoloader and no file of the
 * release, because it replaces the release while it runs. A request with a
 * valid token deletes the script at the end, whatever the outcome.
 *
 * docs/08-deployment.md, section "Deployment with GitHub Actions".
 */

final class UnpackException extends \RuntimeException
{
    public function __construct(
        public readonly string $detail,
        public readonly int $status,
        public readonly ?string $step = null,
    ) {
        parent::__construct($detail);
    }
}

/** Filesystem calls that stop with an UnpackException naming the failed step. */
final class UnpackFiles
{
    private const MODE_DIRECTORY = 0755;
    private const MODE_FILE = 0644;
    private const MODE_SECRET = 0600;
    /** @return list<string> */
    public static function entries(string $dir): array
    {
        $entries = scandir($dir);
        if (false === $entries) {
            throw new UnpackException("cannot read the directory $dir", 500, 'scandir');
        }

        return array_values(array_diff($entries, ['.', '..']));
    }

    /**
     * @param list<string> $exclude
     * @return list<string>
     */
    public static function rootFiles(string $dir, array $exclude = []): array
    {
        $files = [];
        foreach (self::entries($dir) as $name) {
            if (is_file("$dir/$name") && !in_array($name, $exclude, true)) {
                $files[] = $name;
            }
        }

        return $files;
    }

    public static function mkdir(string $dir): void
    {
        if (!is_dir($dir)) {
            self::attempt(static fn () => mkdir($dir, 0755, true), 'mkdir', "cannot create the directory $dir");
        }
    }

    public static function rename(string $from, string $to): void
    {
        self::attempt(static fn () => rename($from, $to), 'rename', "cannot rename $from to $to");
    }

    /** The copy gets the mode of the original unless the caller names one: copy() alone does not keep it. */
    public static function copy(string $from, string $to, ?int $mode = null): void
    {
        self::attempt(static fn () => copy($from, $to), 'copy', "cannot copy $from to $to");
        $original = fileperms($from);
        self::chmod($to, $mode ?? (false === $original ? self::MODE_FILE : $original));
    }

    public static function chmod(string $path, int $mode): void
    {
        self::attempt(static fn () => chmod($path, $mode), 'chmod', "cannot set the mode of $path");
    }


    public static function create(string $file): void
    {
        self::attempt(static fn () => touch($file), 'create', "cannot create the file $file");
    }
    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                self::attempt(static fn () => rmdir($entry->getPathname()), 'remove', "cannot remove {$entry->getPathname()}");
                continue;
            }
            self::attempt(static fn () => unlink($entry->getPathname()), 'remove', "cannot remove {$entry->getPathname()}");
        }
        self::attempt(static fn () => rmdir($dir), 'remove', "cannot remove $dir");
    }
    /** ZipArchive writes every entry 0644, whatever the archive says. */
    public static function setReleaseModes(string $dir): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            if ($entry->isDir()) {
                self::chmod($entry->getPathname(), self::MODE_DIRECTORY);
                continue;
            }
            self::chmod($entry->getPathname(), '.env.local.php' === $entry->getBasename() ? self::MODE_SECRET : self::MODE_FILE);
        }
    }

    /** Copies the files under var/ of $source over the ones in var/ of $target; everything else in var/ stays. */
    public static function overlayVar(string $source, string $target): void
    {
        $dir = "$source/var";
        if (!is_dir($dir)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            if ($entry->isDir()) {
                continue;
            }
            $file = "$target/var/".substr($entry->getPathname(), strlen($dir) + 1);
            self::mkdir(dirname($file));
            self::copy($entry->getPathname(), $file, self::MODE_FILE);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function readRelease(string $dir): array
    {
        $release = [];
        $lines = file("$dir/RELEASE");
        foreach (false === $lines ? [] : $lines as $line) {
            if (str_contains($line, ': ')) {
                [$key, $value] = explode(': ', rtrim($line, "\r\n"), 2);
                $release[$key] = $value;
            }
        }

        return $release;
    }

    /** @param \Closure(): mixed $operation */
    private static function attempt(\Closure $operation, string $step, string $message): void
    {
        set_error_handler(static function (int $number, string $text): never {
            throw new \ErrorException($text, 0, $number);
        });
        try {
            $operation();
        } catch (\ErrorException $e) {
            throw new UnpackException("$message: {$e->getMessage()}", 500, $step);
        } finally {
            restore_error_handler();
        }
    }
}

/**
 * @phpstan-type SwitchResult array{ok: bool, release: array<string, string>, switched: list<string>, removed: list<string>}
 */
final class Unpack
{
    /** sha256 of the deployment token, as hex. tools/prepare-unpack.php fills it in. */
    public const TOKEN_HASH = '__TOKEN_HASH__';

    /** sha256 of the archive, as hex. Empty in a script that only rolls back. */
    public const ARCHIVE_SHA256 = '__ARCHIVE_SHA256__';

    private const LOCK_FILE = '.release.lock';
    private const INCOMING = '.release-new';
    private const PREVIOUS = '.release-old';
    private const FAILED = '.release-failed';
    /** Switched as a whole, before the root files and public/. */
    private const DIRECTORIES = ['app', 'bin', 'config', 'src', 'vendor'];
    private const REQUIRED = ['RELEASE', 'public/index.php', 'vendor/autoload.php', '.env.local.php'];
    private const CACHE_DIR = 'var/cache/prod';

    /** Root files a release owns. Whatever else lies in the project directory stays where it is. */
    private const MANAGED_ROOT_FILES = ['.env.local.php', '.htaccess', '.htpasswd', 'composer.json', 'composer.lock', 'LICENSE', 'RELEASE'];
    /** Written into the backup directory when the switch is complete; see rollback(). */
    private const COMPLETE = '.complete';
    public function __construct(
        private readonly string $projectDir,
        private readonly string $archivePath,
        private readonly string $tokenHash,
        private readonly string $archiveSha256,
    ) {
    }

    /**
     * @return array{ok: bool, mode: string, release: array<string, string>, switched: list<string>, removed: list<string>}
     */
    public function run(string $mode, string $token): array
    {
        if (!hash_equals($this->tokenHash, hash('sha256', $token))) {
            throw new UnpackException('unauthorized', 403);
        }

        $lock = fopen($this->projectDir.'/'.self::LOCK_FILE, 'c');
        if (false === $lock) {
            throw new UnpackException("cannot open the lock file in {$this->projectDir}", 500, 'lock');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new UnpackException('another deployment is running', 409);
        }

        try {
            if ('deploy' === $mode) {
                return ['mode' => $mode] + $this->deploy();
            }
            if ('rollback' === $mode) {
                return ['mode' => $mode] + $this->rollback();
            }
            throw new UnpackException('unknown mode', 400);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return SwitchResult */
    private function deploy(): array
    {
        $incoming = $this->projectDir.'/'.self::INCOMING;
        $zip = $this->checkArchive();
        UnpackFiles::removeTree($incoming);
        UnpackFiles::removeTree($this->projectDir.'/'.self::PREVIOUS);
        if (!$zip->extractTo($incoming)) {
            throw new UnpackException("cannot extract {$this->archivePath}", 500, 'extract');
        }
        $zip->close();

        $missing = array_filter(self::REQUIRED, static fn (string $file): bool => !is_file("$incoming/$file"));
        if ([] !== $missing) {
            UnpackFiles::removeTree($incoming);
            throw new UnpackException('archive is not a release', 409);
        }
        UnpackFiles::setReleaseModes($incoming);
        $result = $this->switch(self::PREVIOUS, self::INCOMING);
        // From here on, a rollback may remove what this release added.
        UnpackFiles::create($this->projectDir.'/'.self::PREVIOUS.'/'.self::COMPLETE);
        UnpackFiles::overlayVar($incoming, $this->projectDir);
        UnpackFiles::removeTree($incoming);
        UnpackFiles::removeTree($this->projectDir.'/'.self::CACHE_DIR);

        return $result;
    }

    /**
     * Opens the archive, so that nothing below changes the installation
     * before the archive is known to be complete.
     */
    private function checkArchive(): ZipArchive
    {
        $checksum = is_file($this->archivePath) ? hash_file('sha256', $this->archivePath) : false;
        if ('' === $this->archiveSha256) {
            throw new UnpackException('the script carries no checksum of the archive', 500, 'checksum');
        }
        if (false === $checksum || !hash_equals($this->archiveSha256, $checksum)) {
            throw new UnpackException('archive checksum mismatch', 409);
        }
        $zip = new ZipArchive();
        if (true !== $zip->open($this->archivePath)) {
            throw new UnpackException("cannot open the archive {$this->archivePath}", 500, 'open');
        }
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            // ZipArchive drops such entries itself; refusing them keeps the listing honest.
            if (false === $name || str_starts_with($name, '/') || in_array('..', explode('/', $name), true)) {
                $zip->close();
                throw new UnpackException('archive contains an invalid path', 409);
            }
        }

        return $zip;
    }


    /**
     * Moves the entries of the running release into the $backup directory
     * and the entries of the $source directory into their place: directories
     * and root files as a whole, public/ child by child because public/ is
     * the document root and has to stay. Directories and root files of the
     * running release that $source lacks are moved away too and listed in "removed".
     *
     * @return SwitchResult
     */
    private function switch(string $backup, string $source): array
    {
        $backupDir = $this->projectDir.'/'.$backup;
        $sourceDir = $this->projectDir.'/'.$source;
        $switched = [];
        UnpackFiles::mkdir($backupDir);

        $removed = [];
        foreach (self::DIRECTORIES as $directory) {
            if (is_dir("$sourceDir/$directory")) {
                $this->switchEntry($directory, $backupDir, $sourceDir);
                $switched[] = $directory;
                continue;
            }
            if (is_dir("$this->projectDir/$directory")) {
                UnpackFiles::rename("$this->projectDir/$directory", "$backupDir/$directory");
                $removed[] = $directory;
            }
        }
        $files = UnpackFiles::rootFiles($sourceDir, [self::COMPLETE]);
        foreach ($files as $file) {
            $this->switchEntry($file, $backupDir, $sourceDir);
            $switched[] = $file;
        }
        // Only files a release owns: whatever else lies in the project directory stays.
        $managed = array_intersect(UnpackFiles::rootFiles($this->projectDir, [basename($this->archivePath), self::LOCK_FILE]), self::MANAGED_ROOT_FILES);
        $surplus = array_diff($managed, $files);
        foreach ($surplus as $file) {
            UnpackFiles::rename("$this->projectDir/$file", "$backupDir/$file");
        }

        $this->switchPublic("$backupDir/public", "$sourceDir/public");

        return [
            'ok' => true,
            'release' => UnpackFiles::readRelease($this->projectDir),
            'switched' => [...$switched, 'public'],
            'removed' => [...$removed, ...array_values($surplus)],
        ];
    }

    /**
     * Puts back only what the $source directory holds. After a deployment that
     * stopped half way the entries it never moved are not in the backup: they
     * are the running release already and stay.
     *
     * @return SwitchResult
     */
    private function restore(string $backup, string $source): array
    {
        $backupDir = $this->projectDir.'/'.$backup;
        $sourceDir = $this->projectDir.'/'.$source;
        $switched = [];
        UnpackFiles::mkdir($backupDir);

        foreach (self::DIRECTORIES as $directory) {
            if (is_dir("$sourceDir/$directory")) {
                $this->switchEntry($directory, $backupDir, $sourceDir);
                $switched[] = $directory;
            }
        }
        foreach (UnpackFiles::rootFiles($sourceDir, [self::COMPLETE]) as $file) {
            $this->switchEntry($file, $backupDir, $sourceDir);
            $switched[] = $file;
        }
        if (is_dir("$sourceDir/public")) {
            UnpackFiles::mkdir("$backupDir/public");
            foreach (UnpackFiles::entries("$sourceDir/public") as $name) {
                $this->switchPublicChild($name, $this->projectDir.'/public', "$sourceDir/public", "$backupDir/public");
            }
            $switched[] = 'public';
        }

        return [
            'ok' => true,
            'release' => UnpackFiles::readRelease($this->projectDir),
            'switched' => $switched,
            'removed' => [],
        ];
    }
    private function switchEntry(string $name, string $backupDir, string $sourceDir): void
    {
        $current = "$this->projectDir/$name";
        if (file_exists($current)) {
            UnpackFiles::rename($current, "$backupDir/$name");
        }
        UnpackFiles::rename("$sourceDir/$name", $current);
    }

    private function switchPublic(string $backup, string $source): void
    {
        $public = $this->projectDir.'/public';
        if (!is_dir($source)) {
            return;
        }
        UnpackFiles::mkdir($backup);
        $current = array_filter(
            UnpackFiles::entries($public),
            static fn (string $name): bool => !str_starts_with($name, 'unpack-') || !str_ends_with($name, '.php'),
        );
        $incoming = UnpackFiles::entries($source);
        foreach ($incoming as $name) {
            $this->switchPublicChild($name, $public, $source, $backup);
        }
        foreach (array_diff($current, $incoming) as $name) {
            UnpackFiles::rename("$public/$name", "$backup/$name");
        }
    }

    /** A file is copied to $backup first and then replaced by one rename, so public/ stays reachable. */
    private function switchPublicChild(string $name, string $public, string $source, string $backup): void
    {
        $current = "$public/$name";
        if (!file_exists($current)) {
            UnpackFiles::rename("$source/$name", $current);
            return;
        }
        if (is_file($current) && is_file("$source/$name")) {
            UnpackFiles::copy($current, "$backup/$name");
            UnpackFiles::rename("$source/$name", $current);
            return;
        }
        UnpackFiles::rename($current, "$backup/$name");
        UnpackFiles::rename("$source/$name", $current);
    }


    /** @return SwitchResult */
    private function rollback(): array
    {
        $previous = $this->projectDir.'/'.self::PREVIOUS;
        if (!is_dir($previous)) {
            throw new UnpackException('nothing to roll back to', 409);
        }
        UnpackFiles::removeTree($this->projectDir.'/'.self::FAILED);
        UnpackFiles::removeTree($this->projectDir.'/'.self::INCOMING);
        // After a deployment that stopped half way, the entries it never moved are not in the backup: they stay.
        $result = is_file($previous.'/'.self::COMPLETE)
            ? $this->switch(self::FAILED, self::PREVIOUS)
            : $this->restore(self::FAILED, self::PREVIOUS);
        UnpackFiles::removeTree($this->projectDir.'/'.self::FAILED);
        UnpackFiles::removeTree($previous);
        UnpackFiles::removeTree($this->projectDir.'/'.self::CACHE_DIR);

        return $result;
    }

}

/** The HTTP entry point of the prepared script. */
final class UnpackScript
{
    /** Answers the request; the return value is the exit code. */
    public static function run(): int
    {
        set_time_limit(120);
        ignore_user_abort(true);
        error_reporting(E_ALL);
        ini_set('display_errors', '0');

        [$status, $body] = self::execute();
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";

        return 200 === $status ? 0 : 1;
    }

    /** @return array{int, array<string, mixed>} */
    private static function execute(): array
    {
        // The script lies in public/ of the installation.
        $projectDir = dirname(__DIR__);
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            return [405, ['detail' => 'method not allowed']];
        }
        $request = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($request) || !is_string($request['token'] ?? null) || !is_string($request['mode'] ?? null)) {
            return [400, ['detail' => 'invalid json']];
        }

        $unpack = new Unpack($projectDir, "$projectDir/release.zip", Unpack::TOKEN_HASH, Unpack::ARCHIVE_SHA256);
        $status = 500;
        $removed = false;
        try {
            $body = $unpack->run($request['mode'], $request['token']);
            $status = 200;
        } catch (UnpackException $e) {
            $status = $e->status;
            $body = ['detail' => $e->detail];
            if (null !== $e->step) {
                $body['step'] = $e->step;
            }
        } catch (\Throwable $e) {
            $status = 500;
            $body = ['detail' => $e->getMessage(), 'step' => 'unexpected'];
        } finally {
            // The script goes after every request that knew the token, whatever the outcome.
            if (403 !== $status) {
                $removed = unlink(__FILE__);
            }
        }
        if (200 === $status) {
            $body['script_removed'] = $removed;
        }

        return [$status, $body];
    }
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (is_string($script) && realpath($script) === __FILE__) {
    exit(UnpackScript::run());
}
