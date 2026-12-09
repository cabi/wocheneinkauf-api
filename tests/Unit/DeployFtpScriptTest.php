<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/*
 * tools/deploy-ftp.sh --dry-run (docs/08-deployment.md, "Deployment with GitHub
 * Actions"): prints the command list for lftp without connecting. The order of
 * the commands matters while the upload runs, because every command changes
 * the installation on the server at once.
 */

it('uploads the password file of the web client before public/', function (): void {
    $release = ftpRelease(['app', 'public', 'vendor'], ['.env.local.php', '.htaccess', '.htpasswd', 'RELEASE']);

    try {
        $commands = ftpCommands($release);

        $password = ftpPosition($commands, 'put -O "/" "'.$release.'/.htpasswd"');
        $mode = ftpPosition($commands, 'chmod 644 "/.htpasswd"');
        $public = ftpPosition($commands, 'mirror -R --delete --upload-older -v -- "'.$release.'/public" "/public"');
        Assert::assertLessThan($public, $password, 'public/.htaccess refers to the password file: Apache answers 500 while it is missing');
        Assert::assertSame($password + 1, $mode, 'the mode follows the upload directly');
        Assert::assertCount(2, array_filter($commands, fn (string $command): bool => str_contains($command, '.htpasswd')), 'the file is uploaded once');
    } finally {
        ftpRemove($release);
    }
});

it('mirrors public/ as the last directory', function (): void {
    $release = ftpRelease(['app', 'public', 'var', 'vendor'], ['.env.local.php', 'RELEASE']);

    try {
        $commands = ftpCommands($release);

        $mirrors = array_values(array_filter($commands, fn (string $command): bool => str_starts_with($command, 'mirror ')));
        Assert::assertCount(4, $mirrors);
        Assert::assertStringContainsString('/public" "/public"', $mirrors[3], 'the other directories come first: a missing installation directory exists before public/ needs the password file');
        Assert::assertSame([], array_values(array_filter($commands, fn (string $command): bool => str_contains($command, '.htpasswd'))), 'no password file, no command for it');
    } finally {
        ftpRemove($release);
    }
});

it('uploads the env file alone with --env-only', function (): void {
    $release = ftpRelease(['public'], ['.env.local.php', '.htpasswd']);

    try {
        Assert::assertSame(
            ['cls -1 -a "/"', 'put -O "/" "'.$release.'/.env.local.php"', 'chmod 600 "/.env.local.php"', 'quit'],
            ftpCommands($release, ['--env-only']),
        );
    } finally {
        ftpRemove($release);
    }
});

/**
 * A release directory with the given directories and files, in the temporary
 * directory of the system.
 *
 * @param list<string> $directories
 * @param list<string> $files
 */
function ftpRelease(array $directories, array $files): string
{
    $dir = sys_get_temp_dir().'/wek-deploy-ftp-'.bin2hex(random_bytes(4));
    foreach ($directories as $directory) {
        Assert::assertTrue(mkdir($dir.'/'.$directory, 0775, true), "the directory $directory of the test release is created");
    }
    foreach ($files as $file) {
        Assert::assertNotFalse(file_put_contents($dir.'/'.$file, "x\n"), "the file $file of the test release is written");
    }

    return $dir;
}

/**
 * The command list of a dry run for the release, without the settings of lftp.
 *
 * @param list<string> $arguments further arguments of the script
 *
 * @return list<string>
 */
function ftpCommands(string $release, array $arguments = []): array
{
    $command = implode(' ', [
        'FTP_HOST=ftp://example.org',
        'FTP_USER=user',
        'FTP_PASSWORD=password',
        'FTP_REMOTE_DIR=/',
        'RELEASE_DIR='.escapeshellarg($release),
        escapeshellarg(dirname(__DIR__, 2).'/tools/deploy-ftp.sh'),
        '--dry-run',
        ...$arguments,
    ]);
    $lines = [];
    exec($command.' 2>&1', $lines, $code);
    Assert::assertSame(0, $code, implode("\n", $lines));

    return array_values(array_map('trim', array_filter(
        $lines,
        fn (string $line): bool => str_starts_with($line, '      ') && !str_starts_with(trim($line), 'set '),
    )));
}

/**
 * The position of the command in the list; the whole list is printed when the
 * command is missing.
 *
 * @param list<string> $commands
 */
function ftpPosition(array $commands, string $command): int
{
    $position = array_search($command, $commands, true);
    Assert::assertIsInt($position, "Missing command: $command\n".implode("\n", $commands));

    return $position;
}

function ftpRemove(string $dir): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        Assert::assertTrue($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()), "removed: {$item->getPathname()}");
    }
    Assert::assertTrue(rmdir($dir), "removed: $dir");
}
