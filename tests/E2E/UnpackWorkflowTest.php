<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;
use App\Tests\E2E\WebPassword;
use PHPUnit\Framework\Assert;

/*
 * Runs the deployment of the workflow against the staging project, over HTTPS:
 * packs the release there, uploads the archive and the prepared script into
 * the installation directory, calls the script and checks the result. The
 * staging project mounts the checkout, so the test reaches the installation
 * directory through var/stage/app. The files it writes there belong to the
 * owner of the directory: the PHP of the staging project runs as that user.
 *
 * Active with E2E_UNPACK=1 only (make test-e2e UNPACK=1), after make
 * release-stage. It ends with a plain deployment, so the stage serves the
 * release of the checkout again.
 */

/** The installation directory of the staging project, as the test process sees it. */
function unpackStage(): string
{
    return dirname(__DIR__, 2).'/var/stage/app';
}

function unpackEnabled(): bool
{
    return '1' === getenv('E2E_UNPACK');
}

/** A token for one deployment: the test sends it in the request body only. */
function unpackToken(): string
{
    return bin2hex(random_bytes(16));
}

function unpackStageRead(string $file): string
{
    $content = file_get_contents($file);
    Assert::assertNotFalse($content, "read $file");

    return $content;
}

function unpackStageRemove(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if (!$entry instanceof SplFileInfo) {
            continue;
        }
        if ($entry->isDir()) {
            rmdir($entry->getPathname());
            continue;
        }
        unlink($entry->getPathname());
    }
    rmdir($dir);
}

/** Gives a file to the owner of the stage, when the test runs as another user (root in ddev). */
function unpackOwn(string $file): void
{
    $owner = fileowner(unpackStage());
    Assert::assertNotFalse($owner);
    if (fileowner($file) !== $owner) {
        $group = filegroup(unpackStage());
        Assert::assertNotFalse($group);
        Assert::assertTrue(chown($file, $owner), "chown $file");
        Assert::assertTrue(chgrp($file, $group), "chgrp $file");
    }
}

/**
 * Packs the stage into $zip. With $release, the RELEASE file inside the
 * archive gets that line appended: the deployed release differs from the one
 * on the stage, and the rollback must remove the line again.
 */
function unpackPack(string $zip, ?string $release = null): void
{
    $stage = unpackStage();
    $zipFile = new ZipArchive();
    Assert::assertTrue($zipFile->open($zip, ZipArchive::CREATE));
    // SELF_FIRST yields every directory, empty ones too, like zip -r does.
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }
        $name = substr($file->getPathname(), strlen($stage) + 1);
        // The data of the running stage and the files of an earlier deployment stay out.
        if (preg_match('~^(var/(cache|images|log)/|\.release|public/unpack-|release\.zip$)~', $name) === 1) {
            continue;
        }
        if ('RELEASE' === $name && null !== $release) {
            Assert::assertTrue($zipFile->addFromString($name, unpackStageRead($file->getPathname()).$release));
            continue;
        }
        if ($file->isDir()) {
            Assert::assertTrue($zipFile->addEmptyDir($name), "add $name");
            continue;
        }
        Assert::assertTrue($zipFile->addFile($file->getPathname(), $name), "add $name");
    }
    Assert::assertTrue($zipFile->close());
    chmod($zip, 0644);
    unpackOwn($zip);
}

/** Prepares the script into public/ of the stage and returns its name. */
function unpackPrepare(string $token, ?string $archive): string
{
    $name = 'unpack-'.bin2hex(random_bytes(16)).'.php';
    $command = implode(' ', [
        'WOCHENEINKAUF_DEPLOY_TOKEN='.escapeshellarg($token),
        escapeshellarg(PHP_BINARY),
        escapeshellarg(dirname(__DIR__, 2).'/tools/prepare-unpack.php'),
        escapeshellarg(unpackStage()."/public/$name"),
        ...null === $archive ? [] : [escapeshellarg($archive)],
    ]);
    $lines = [];
    exec($command.' 2>&1', $lines, $code);
    Assert::assertSame(0, $code, implode("\n", $lines));
    Assert::assertSame(['file' => unpackStage()."/public/$name", 'name' => $name], json_decode(implode("\n", $lines), true));
    unpackOwn(unpackStage()."/public/$name");

    return $name;
}

/** @return array<string, mixed> */
function unpackPost(string $token, string $name, string $mode): array
{
    $response = E2ETestCase::request('POST', "/$name", ['json' => ['token' => $token, 'mode' => $mode], ...WebPassword::auth()]);
    Assert::assertSame(200, $response->status, $response->raw);
    Assert::assertSame('application/json', $response->headers['content-type'] ?? '', $response->raw);
    $ok = $response->json['ok'] ?? null;
    Assert::assertTrue($ok, $response->raw);

    return $response->json;
}

function unpackHealth(): void
{
    $response = E2ETestCase::request('GET', '/healthz');
    Assert::assertSame(200, $response->status, $response->raw);
}

/**
 * Parses the RELEASE file of the stage into [key => value].
 *
 * @return array<string, string>
 */
function unpackRelease(): array
{
    $release = [];
    $lines = file(unpackStage().'/RELEASE');
    foreach (false === $lines ? [] : $lines as $line) {
        if (str_contains($line, ': ')) {
            [$key, $value] = explode(': ', rtrim($line, "\n"), 2);
            $release[$key] = $value;
        }
    }

    return $release;
}

/** Removes what a deployment leaves on the stage: the archive, the lock file and the previous release. */
function unpackClean(): void
{
    $stage = unpackStage();
    foreach (["$stage/release.zip", "$stage/.release.lock"] as $file) {
        if (file_exists($file)) {
            unlink($file);
        }
    }
    $scripts = glob("$stage/public/unpack-*.php");
    foreach (false === $scripts ? [] : $scripts as $script) {
        unlink($script);
    }
    foreach (['.release-old', '.release-new', '.release-failed'] as $dir) {
        if (is_dir("$stage/$dir")) {
            unpackStageRemove("$stage/$dir");
        }
    }
}

describe('unpack workflow', function (): void {
    beforeEach(function (): void {
        if (!unpackEnabled()) {
            Assert::markTestSkipped('E2E_UNPACK=1 runs the deployment against the staging project.');
        }
        Assert::assertFileExists(unpackStage().'/RELEASE', 'the staging project has a release: make release-stage');
        unpackClean();
    });

    afterEach(function (): void {
        if (unpackEnabled()) {
            unpackClean();
        }
    });

    it('deploys an archive over HTTPS, rolls back and deploys again', function (): void {
        $stage = unpackStage();
        $release = unpackRelease();
        $zip = "$stage/release.zip";

        unpackPack($zip, "test: new\n");
        $token = unpackToken();
        $name = unpackPrepare($token, $zip);

        $deployed = unpackPost($token, $name, 'deploy');

        expect($deployed['mode'])->toBe('deploy');
        expect($deployed['release'])->toBe($release + ['test' => 'new']);
        expect($deployed['switched'])->toContain('public', 'vendor', 'app', 'RELEASE');
        expect($deployed['script_removed'])->toBeTrue();
        Assert::assertStringContainsString('test: new', unpackStageRead("$stage/RELEASE"));
        Assert::assertFileDoesNotExist("$stage/public/$name");
        Assert::assertFileExists("$stage/.release-old/RELEASE");
        unpackHealth();
        // The cleanup step of the workflow removes the archive; the script removed itself.
        Assert::assertTrue(unlink($zip));

        $rollbackToken = unpackToken();
        $rollback = unpackPrepare($rollbackToken, null);

        $rolledBack = unpackPost($rollbackToken, $rollback, 'rollback');

        expect($rolledBack['mode'])->toBe('rollback');
        expect($rolledBack['release'])->toBe($release);
        expect($rolledBack['script_removed'])->toBeTrue();
        Assert::assertSame($release, unpackRelease(), 'the RELEASE of the stage is back');
        Assert::assertDirectoryDoesNotExist("$stage/.release-failed");
        unpackHealth();

        unpackPack($zip);
        $plainToken = unpackToken();
        $plain = unpackPrepare($plainToken, $zip);

        $again = unpackPost($plainToken, $plain, 'deploy');

        expect($again['release'])->toBe($release);
        expect($again['mode'])->toBe('deploy');
        unpackHealth();
        Assert::assertFileExists("$stage/.release-old/RELEASE", 'the plain deployment keeps the previous release');
    });

    it('answers 403 to a wrong token and keeps the script', function (): void {
        $name = unpackPrepare(unpackToken(), null);

        $response = E2ETestCase::request('POST', "/$name", ['json' => ['token' => unpackToken(), 'mode' => 'rollback'], ...WebPassword::auth()]);

        Assert::assertSame(403, $response->status, $response->raw);
        Assert::assertSame('unauthorized', $response->json['detail'] ?? null, $response->raw);
        Assert::assertFileExists(unpackStage()."/public/$name");
        Assert::assertDirectoryDoesNotExist(unpackStage().'/.release-failed');
        unpackHealth();
    });

    it('answers 409 to a rollback without a previous release and removes the script', function (): void {
        $token = unpackToken();
        $name = unpackPrepare($token, null);

        $response = E2ETestCase::request('POST', "/$name", ['json' => ['token' => $token, 'mode' => 'rollback'], ...WebPassword::auth()]);

        Assert::assertSame(409, $response->status, $response->raw);
        Assert::assertSame('nothing to roll back to', $response->json['detail'] ?? null, $response->raw);
        Assert::assertFileDoesNotExist(unpackStage()."/public/$name");
        unpackHealth();
    });

    it('answers 400 to an unknown mode and removes the script', function (): void {
        $token = unpackToken();
        $name = unpackPrepare($token, null);

        $response = E2ETestCase::request('POST', "/$name", ['json' => ['token' => $token, 'mode' => 'redo'], ...WebPassword::auth()]);

        Assert::assertSame(400, $response->status, $response->raw);
        Assert::assertSame('unknown mode', $response->json['detail'] ?? null, $response->raw);
        Assert::assertFileDoesNotExist(unpackStage()."/public/$name");
        unpackHealth();
    });
});
