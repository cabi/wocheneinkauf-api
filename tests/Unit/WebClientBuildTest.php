<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/*
 * PHP only, no Python twin: tools/build-release.php takes the web client from
 * app/web without building it, so a source changed after the last build would
 * ship as the outdated client. WebClient::newerSources() names such files for
 * the warning of WebClient::ensureBuilt().
 */

require_once dirname(__DIR__, 2).'/tools/build-release.php';

const WEB_CLIENT_TEST_DIR = 'wek-web-client-test';

/** Removes the project directory of the previous test. */
function webClientRemove(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }
        if (!$file->isDir() || $file->isLink()) {
            unlink($file->getPathname());
            continue;
        }
        rmdir($file->getPathname());
    }
    rmdir($dir);
}

/** Creates a project directory with a built web client of the given age and returns its path. */
function webClientProject(int $builtAgoSeconds): string
{
    $dir = sys_get_temp_dir().'/'.WEB_CLIENT_TEST_DIR;
    webClientRemove($dir);
    Assert::assertTrue(mkdir($dir.'/app/web', 0775, true), 'the build directory is created');
    Assert::assertTrue(mkdir($dir.'/web/src', 0775, true), 'the sources directory is created');
    Assert::assertNotFalse(file_put_contents($dir.'/app/web/index.html', '<!doctype html>'), 'the built index.html is written');
    Assert::assertTrue(touch($dir.'/app/web/index.html', time() - $builtAgoSeconds), 'the build gets its age');

    return $dir;
}

/** Writes a file of the project and sets its modification time. */
function webClientFile(string $dir, string $relativePath, int $modifiedAgoSeconds): void
{
    $path = $dir.'/'.$relativePath;
    Assert::assertTrue(is_dir(dirname($path)) || mkdir(dirname($path), 0775, true), 'the directory of '.$relativePath.' exists');
    Assert::assertNotFalse(file_put_contents($path, 'x'), $relativePath.' is written');
    Assert::assertTrue(touch($path, time() - $modifiedAgoSeconds), $relativePath.' gets its age');
}

describe('web client of the release', function (): void {
    it('names the sources that changed after the build', function (): void {
        $project = webClientProject(100);
        webClientFile($project, 'web/src/ui/app.ts', 10);
        webClientFile($project, 'web/index.html', 50);
        webClientFile($project, 'web/src/main.ts', 150);

        Assert::assertSame(['web/index.html', 'web/src/ui/app.ts'], WebClient::newerSources($project));
    });

    it('ignores files that are no sources of the client', function (): void {
        $project = webClientProject(100);
        webClientFile($project, 'web/node_modules/vite/dist/index.js', 10);
        webClientFile($project, 'web/tests/api.spec.ts', 10);
        webClientFile($project, 'web/README.md', 10);
        webClientFile($project, 'app/web/assets/index.js', 10);

        Assert::assertSame([], WebClient::newerSources($project));
    });

    it('names nothing when the build is newer than every source', function (): void {
        $project = webClientProject(100);
        webClientFile($project, 'web/src/ui/app.ts', 150);
        webClientFile($project, 'web/public/logo.svg', 150);

        Assert::assertSame([], WebClient::newerSources($project));
    });

    it('names nothing without a build', function (): void {
        Assert::assertSame([], WebClient::newerSources(sys_get_temp_dir().'/wek-web-client-missing'));
    });
});
