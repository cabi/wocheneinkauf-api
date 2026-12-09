<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/*
 * Tests tools/unpack.php, the script that swaps a release on the server.
 *
 * Every case builds an installation in a temporary directory, zips a new
 * release and runs the Unpack class directly. The token hash and the archive
 * checksum are constructor arguments of Unpack: a class constant cannot be
 * changed at runtime, and the prepared script fills the placeholders of the
 * constants before the upload.
 */

require_once dirname(__DIR__, 2).'/tools/unpack.php';

const UNPACK_TOKEN = '0123456789abcdef0123456789abcdef';

/** Files of the installation on the server, before the deployment. */
const UNPACK_INSTALLATION = [
    'public/index.php' => 'old index',
    'public/.htaccess' => 'old htaccess',
    'public/extra.txt' => 'old extra',
    'app/old.txt' => 'old app',
    'vendor/autoload.php' => 'old autoload',
    '.env.local.php' => 'old env',
    'composer.lock' => 'old root file',
    'RELEASE' => "Wocheneinkauf server release\ncommit: old\n",
    'var/.htaccess' => 'old var htaccess',
    'var/images/1/photo.jpg' => 'photo',
    'var/log/x.log' => 'log',
    'var/cache/prod/x' => 'cache',
];

/** Files of the new release inside the archive. */
const UNPACK_RELEASE = [
    'app/new.txt' => 'new app',
    'bin/console' => 'new bin',
    'vendor/autoload.php' => 'new autoload',
    'public/index.php' => 'new index',
    'public/.htaccess' => 'new htaccess',
    'public/new.txt' => 'new file',
    'public/build/app.js' => 'new asset',
    '.env.local.php' => 'new env',
    '.htpasswd' => 'new htpasswd',
    'RELEASE' => "Wocheneinkauf server release\ncommit: new\n",
    'var/.htaccess' => 'new var htaccess',
];

function unpackTokenHash(): string
{
    return hash('sha256', UNPACK_TOKEN);
}

function unpackWrite(string $file, string $content): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    if (false === file_put_contents($file, $content)) {
        throw new RuntimeException("cannot write $file");
    }
}

function unpackRead(string $file): string
{
    $content = file_get_contents($file);
    if (false === $content) {
        throw new RuntimeException("cannot read $file");
    }

    return $content;
}

function unpackMode(string $file): string
{
    return sprintf('%04o', (new SplFileInfo($file))->getPerms() & 0777);
}

function unpackRemove(string $path): void
{
    if (!is_dir($path)) {
        if (file_exists($path)) {
            unlink($path);
        }

        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
            continue;
        }
        unlink($file->getPathname());
    }
    rmdir($path);
}

/** Builds the installation of UNPACK_INSTALLATION and returns its directory. */
function unpackInstallation(): string
{
    $dir = sys_get_temp_dir().'/wek-unpack-'.bin2hex(random_bytes(4));
    foreach (UNPACK_INSTALLATION as $name => $content) {
        unpackWrite("$dir/$name", $content);
    }
    // The modes a deployment leaves, independent of the umask of the test process.
    foreach (array_keys(UNPACK_INSTALLATION) as $name) {
        chmod("$dir/$name", is_dir("$dir/$name") ? 0755 : 0644);
    }
    chmod("$dir/.env.local.php", 0600);
    return $dir;
}

/**
 * Zips the entries into release.zip of the installation and returns its path.
 *
 * @param array<string, string> $entries
 */
function unpackArchive(string $dir, array $entries = UNPACK_RELEASE): string
{
    $file = "$dir/release.zip";
    $zip = new ZipArchive();
    Assert::assertTrue($zip->open($file, ZipArchive::CREATE));

    foreach ($entries as $name => $content) {
        Assert::assertTrue($zip->addFromString($name, $content));
    }
    Assert::assertTrue($zip->close());

    return $file;
}

function unpackChecksum(string $archive): string
{
    $hash = hash_file('sha256', $archive);
    if (false === $hash) {
        throw new RuntimeException("cannot hash $archive");
    }

    return $hash;
}

/**
 * Runs the script with umask 0: a mode that the script does not set would
 * show up as 0666 or 0777 in the test.
 * @return array{ok: bool, mode: string, release: array<string, string>, switched: list<string>, removed: list<string>}
 */
function unpackRun(string $dir, string $archive, string $mode = 'deploy', string $token = UNPACK_TOKEN, string $checksum = ''): array
{
    $hash = '' === $checksum ? unpackChecksum($archive) : $checksum;
    $umask = umask(0);
    try {
        return (new Unpack($dir, $archive, unpackTokenHash(), $hash))->run($mode, $token);
    } finally {
        umask($umask);
    }
}

/** Returns the exception of a failing run, or fails the test. */
function unpackFailure(callable $run): UnpackException
{
    try {
        $run();
    } catch (UnpackException $exception) {
        return $exception;
    }
    Assert::fail('the run should have failed');
}

/**
 * Returns [path below $dir => content] of every file, the archive and .release.lock left out.
 *
 * @return array<string, string>
 */
function unpackSnapshot(string $dir): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }
        $name = substr($file->getPathname(), strlen($dir) + 1);
        if (in_array(basename($name), ['.release.lock', 'release.zip', '.complete'], true)) {
            continue;
        }
        $files[$name] = unpackRead($file->getPathname());
    }

    return $files;
}

/**
 * Returns the files of UNPACK_INSTALLATION that a deployment moves to its backup directory.
 *
 * @return array<string, string>
 */
function unpackOldRelease(): array
{
    $old = UNPACK_INSTALLATION;
    unset($old['var/.htaccess'], $old['var/images/1/photo.jpg'], $old['var/log/x.log'], $old['var/cache/prod/x']);

    return $old;
}

describe('unpack script', function (): void {
    afterEach(function (): void {
        $dirs = glob(sys_get_temp_dir().'/wek-unpack-*');
        foreach (false === $dirs ? [] : $dirs as $dir) {
            unpackRemove($dir);
        }
    });

    it('refuses a wrong token with 403 and changes nothing', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        $before = unpackSnapshot($dir);

        $exception = unpackFailure(fn () => unpackRun($dir, $archive, 'deploy', 'f' . substr(UNPACK_TOKEN, 1)));

        expect($exception->status)->toBe(403);
        expect($exception->detail)->toBe('unauthorized');
        expect(unpackSnapshot($dir))->toEqual($before);
        expect(file_exists("$dir/.release-new"))->toBeFalse();
    });

    it('refuses a wrong archive checksum with 409 and changes nothing', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        $before = unpackSnapshot($dir);

        $exception = unpackFailure(fn () => unpackRun($dir, $archive, 'deploy', UNPACK_TOKEN, hash('sha256', 'other archive')));

        expect($exception->status)->toBe(409);
        expect($exception->detail)->toBe('archive checksum mismatch');
        expect(unpackSnapshot($dir))->toEqual($before);
    });

    it('refuses a missing archive with 409 and changes nothing', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        unpackWrite("$dir/app/marker", 'still here');
        $before = unpackSnapshot($dir);
        $hash = unpackChecksum($archive);
        unlink($archive);
        $exception = unpackFailure(fn () => unpackRun($dir, $archive, 'deploy', UNPACK_TOKEN, $hash));

        expect($exception->status)->toBe(409);
        expect($exception->detail)->toBe('archive checksum mismatch');
        expect(unpackSnapshot($dir))->toEqual($before);
    });

    it('refuses an archive with a path outside the release with 409 and changes nothing', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir, UNPACK_RELEASE + ['../x' => 'evil']);
        $before = unpackSnapshot($dir);

        $exception = unpackFailure(fn () => unpackRun($dir, $archive));

        expect($exception->status)->toBe(409);
        expect($exception->detail)->toBe('archive contains an invalid path');
        expect(unpackSnapshot($dir))->toEqual($before);
        expect(file_exists(dirname($dir).'/x'))->toBeFalse();
    });

    it('refuses an archive that is not a release with 409 and changes nothing', function (string $missing): void {
        $dir = unpackInstallation();
        $entries = UNPACK_RELEASE;
        unset($entries[$missing]);
        $archive = unpackArchive($dir, $entries);
        $before = unpackSnapshot($dir);

        $exception = unpackFailure(fn () => unpackRun($dir, $archive));

        expect($exception->status)->toBe(409);
        expect($exception->detail)->toBe('archive is not a release');
        expect(unpackSnapshot($dir))->toEqual($before);
    })->with(['RELEASE', 'public/index.php', 'vendor/autoload.php', '.env.local.php']);

    it('deploys: switches directories, root files and the children of public/', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);

        $result = unpackRun($dir, $archive);

        expect($result['ok'])->toBeTrue();
        expect($result['mode'])->toBe('deploy');
        expect($result['release'])->toBe(['commit' => 'new']);
        expect($result['switched'])->toBe(['app', 'bin', 'vendor', '.env.local.php', '.htpasswd', 'RELEASE', 'public']);
        expect($result['removed'])->toBe(['composer.lock']);
        foreach (['app/new.txt', 'bin/console', 'vendor/autoload.php', 'public/index.php', 'public/new.txt', 'public/build/app.js', '.env.local.php', '.htpasswd', 'RELEASE'] as $name) {
            expect(unpackRead("$dir/$name"))->toBe(UNPACK_RELEASE[$name]);
        }
        expect(file_exists("$dir/app/old.txt"))->toBeFalse();
        expect(file_exists("$dir/public/extra.txt"))->toBeFalse();
        expect(file_exists("$dir/composer.lock"))->toBeFalse();
        expect(file_exists("$dir/.release-new"))->toBeFalse();
    });

    it('keeps the previous release in .release-old, public/ included', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);

        unpackRun($dir, $archive);

        expect(unpackSnapshot("$dir/.release-old"))->toEqual(unpackOldRelease());
    });

    it('leaves var/ alone and only overlays the files of the archive', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);

        unpackRun($dir, $archive);

        expect(unpackRead("$dir/var/images/1/photo.jpg"))->toBe('photo');
        expect(unpackRead("$dir/var/log/x.log"))->toBe('log');
        expect(unpackRead("$dir/var/.htaccess"))->toBe('new var htaccess');
        expect(file_exists("$dir/var/cache/prod"))->toBeFalse();
    });

    it('sets the modes of the new release', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);

        unpackRun($dir, $archive);

        expect(unpackMode("$dir/.env.local.php"))->toBe('0600');
        foreach (['.htpasswd', 'RELEASE', 'app/new.txt', 'bin/console', 'public/index.php', 'public/build/app.js', 'var/.htaccess'] as $name) {
            expect(unpackMode("$dir/$name"))->toBe('0644');
        }
        foreach (['app', 'bin', 'vendor', 'public/build'] as $name) {
            expect(unpackMode("$dir/$name"))->toBe('0755');
        }
    });

    it('replaces the leftovers of an earlier deployment', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        unpackWrite("$dir/.release-old/stale.txt", 'stale');
        unpackWrite("$dir/.release-new/stale.txt", 'stale');

        unpackRun($dir, $archive);

        expect(file_exists("$dir/.release-old/stale.txt"))->toBeFalse();
        expect(file_exists("$dir/.release-new"))->toBeFalse();
        expect(unpackSnapshot("$dir/.release-old"))->toEqual(unpackOldRelease());
    });

    it('marks the backup of a complete deployment', function (): void {
        $dir = unpackInstallation();

        unpackRun($dir, unpackArchive($dir));

        expect(file_exists("$dir/.release-old/.complete"))->toBeTrue();
    });

    it('keeps a file that no release owns', function (): void {
        $dir = unpackInstallation();
        unpackWrite("$dir/notes.txt", 'a file of the server owner');

        $result = unpackRun($dir, unpackArchive($dir));

        expect($result['removed'])->toBe(['composer.lock']);
        expect(unpackRead("$dir/notes.txt"))->toBe('a file of the server owner');
        expect(file_exists("$dir/.release-old/notes.txt"))->toBeFalse();
    });

    it('rolls back after a deployment that stopped half way', function (): void {
        $dir = unpackInstallation();
        // The deployment moved app/ and vendor/ into its backup and put the new ones in place; nothing else changed.
        mkdir("$dir/.release-old");
        rename("$dir/app", "$dir/.release-old/app");
        rename("$dir/vendor", "$dir/.release-old/vendor");
        unpackWrite("$dir/app/new.txt", 'new app');
        unpackWrite("$dir/vendor/autoload.php", 'new autoload');

        $result = unpackRun($dir, unpackArchive($dir), 'rollback');

        expect($result['removed'])->toBe([]);
        $expected = UNPACK_INSTALLATION;
        unset($expected['var/cache/prod/x']);
        expect(unpackSnapshot($dir))->toEqual($expected);
    });

    it('refuses to deploy from a script without an archive checksum', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        $before = unpackSnapshot($dir);
        $umask = umask(0);

        $exception = unpackFailure(static fn (): array => (new Unpack($dir, $archive, unpackTokenHash(), ''))->run('deploy', UNPACK_TOKEN));

        umask($umask);
        expect($exception->status)->toBe(500);
        expect(unpackSnapshot($dir))->toEqual($before);
    });
    it('keeps the unpack script in public/ while deploying', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        unpackWrite("$dir/public/unpack-0123456789abcdef0123456789abcdef.php", '<?php');

        unpackRun($dir, $archive);

        expect(unpackRead("$dir/public/unpack-0123456789abcdef0123456789abcdef.php"))->toBe('<?php');
        expect(file_exists("$dir/.release-old/public/unpack-0123456789abcdef0123456789abcdef.php"))->toBeFalse();
    });

    it('rolls back to .release-old', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        unpackRun($dir, $archive);
        unpackWrite("$dir/var/cache/prod/x", 'cache');

        $result = unpackRun($dir, $archive, 'rollback');

        expect($result['ok'])->toBeTrue();
        expect($result['mode'])->toBe('rollback');
        expect($result['release'])->toBe(['commit' => 'old']);
        expect($result['switched'])->toBe(['app', 'vendor', '.env.local.php', 'RELEASE', 'composer.lock', 'public']);
        expect($result['removed'])->toBe(['bin', '.htpasswd']);
        $expected = array_merge(UNPACK_INSTALLATION, ['var/.htaccess' => 'new var htaccess']);
        unset($expected['var/cache/prod/x']);
        expect(unpackSnapshot($dir))->toEqual($expected);
        expect(file_exists("$dir/.release-failed"))->toBeFalse();
        expect(file_exists("$dir/.release-old"))->toBeFalse();
        expect(unpackMode("$dir/.env.local.php"))->toBe('0600');
        expect(unpackMode("$dir/public/index.php"))->toBe('0644');
    });

    it('refuses a rollback without .release-old with 409', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        $before = unpackSnapshot($dir);

        $exception = unpackFailure(fn () => unpackRun($dir, $archive, 'rollback'));

        expect($exception->status)->toBe(409);
        expect($exception->detail)->toBe('nothing to roll back to');
        expect(unpackSnapshot($dir))->toEqual($before);
    });

    it('refuses to run while another deployment holds the lock', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);
        Assert::assertNotFalse($lock = fopen("$dir/.release.lock", 'c'));
        Assert::assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        $exception = unpackFailure(fn () => unpackRun($dir, $archive));

        expect($exception->status)->toBe(409);
        expect($exception->detail)->toBe('another deployment is running');
        expect(file_exists("$dir/.release-new"))->toBeFalse();
        flock($lock, LOCK_UN);
        fclose($lock);
    });

    it('keeps the lock for the time of the deployment only', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);

        unpackRun($dir, $archive);
        unpackRun($dir, $archive, 'rollback');

        expect(file_exists("$dir/.release.lock"))->toBeTrue();
        expect(unpackRead("$dir/.release.lock"))->toBe('');
    });

    it('refuses an unknown mode', function (): void {
        $dir = unpackInstallation();
        $archive = unpackArchive($dir);

        $exception = unpackFailure(fn () => unpackRun($dir, $archive, 'reset'));

        expect($exception->status)->toBe(400);
        expect($exception->detail)->toBe('unknown mode');
    });

    it('runs the bootstrap only when the script is called directly', function (): void {
        $lines = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/tools/unpack.php'), $lines, $code);

        expect($code)->toBe(1);
        expect(implode('', $lines))->toBe('{"detail":"method not allowed"}');
    });

    it('can be required without running the bootstrap', function (): void {
        $code = 'require '.var_export(dirname(__DIR__, 2).'/tools/unpack.php', true).'; echo class_exists("Unpack") ? "loaded" : "missing";';
        $lines = [];
        exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code), $lines, $exit);

        expect($exit)->toBe(0);
        expect(implode('', $lines))->toBe('loaded');
    });

    it('starts with the opening tag, so that a web server runs it as PHP', function (): void {
        // A shebang line is printed as text before the script under php-fpm and
        // under CGI, and declare(strict_types=1) is then no longer the first statement.
        $firstLine = strtok((string) file_get_contents(dirname(__DIR__, 2).'/tools/unpack.php'), "\n");

        expect($firstLine)->toBe('<?php');
    });
});
