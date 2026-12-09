<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

function ftpDir(): string
{
    $dir = sys_get_temp_dir().'/wek-deploy-ftp-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);

    return $dir;
}

/**
 * Writes files into a directory and returns it.
 *
 * @param array<string, string> $files
 */
function ftpFiles(string $dir, array $files): string
{
    foreach ($files as $name => $content) {
        if (!is_dir(dirname("$dir/$name"))) {
            mkdir(dirname("$dir/$name"), 0777, true);
        }
        file_put_contents("$dir/$name", $content);
    }

    return $dir;
}

/**
 * Runs the script in a dry run and returns its output and exit code. The
 * password is only in the environment of the process, never on its command
 * line.
 *
 * @param list<string> $arguments
 * @param list<string> $environment
 * @return array{output: string, code: int}
 */
function ftpDryRun(array $arguments, array $environment = []): array
{
    $command = implode(' ', [
        'FTP_HOST=ftp://example.org',
        'FTP_USER=user',
        'FTP_PASSWORD=password',
        'FTP_REMOTE_DIR=/',
        ...$environment,
        escapeshellarg(dirname(__DIR__, 2).'/tools/deploy-ftp.sh'),
        '--dry-run',
        ...array_map('escapeshellarg', $arguments),
    ]);
    $lines = [];
    exec($command.' 2>&1', $lines, $code);

    return ['output' => implode("\n", $lines), 'code' => $code];
}

/**
 * Returns the lftp commands of a dry run, the set commands left out.
 *
 * @param list<string> $arguments
 * @param list<string> $environment
 *
 * @return list<string>
 */
function ftpCommands(array $arguments, array $environment = []): array
{
    $run = ftpDryRun($arguments, $environment);
    Assert::assertSame(0, $run['code'], $run['output']);
    $lines = array_filter(
        explode("\n", $run['output']),
        static fn (string $line): bool => str_starts_with($line, '      ') && !str_starts_with($line, '      set '),
    );

    return array_map('trim', array_values($lines));
}

function ftpRemove(string $path): void
{
    if (!is_dir($path)) {
        unlink($path);

        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }
        if ($file->isDir()) {
            rmdir($file->getPathname());
            continue;
        }
        unlink($file->getPathname());
    }
    rmdir($path);
}

describe('deploy-ftp script', function (): void {
    afterEach(function (): void {
        $dirs = glob(sys_get_temp_dir().'/wek-deploy-ftp-*');
        foreach (false === $dirs ? [] : $dirs as $dir) {
            ftpRemove($dir);
        }
    });

    it('uploads the archive and the unpack script with --archive', function (): void {
        $dir = ftpFiles(ftpDir(), ['release.zip' => 'zip', 'unpack-abc.php' => '<?php']);

        $commands = ftpCommands(['--archive', "$dir/release.zip", "$dir/unpack-abc.php"]);

        expect($commands)->toBe([
            'cls -1 -a "/"',
            'put -O "/" "'.$dir.'/release.zip"',
            'put -O "/public" "'.$dir.'/unpack-abc.php"',
            'quit',
        ]);
    });

    it('names the remote files by their local basename, also in a subdirectory of the server', function (): void {
        $dir = ftpFiles(ftpDir(), ['release.zip' => 'zip', 'unpack-abc.php' => '<?php']);

        $commands = ftpCommands(['--archive', "$dir/release.zip", "$dir/unpack-abc.php"], ['FTP_REMOTE_DIR=/www/project']);

        expect($commands)->toBe([
            'cls -1 -a "/www/project"',
            'put -O "/www/project" "'.$dir.'/release.zip"',
            'put -O "/www/project/public" "'.$dir.'/unpack-abc.php"',
            'quit',
        ]);
    });

    it('refuses --archive without a script and with a missing file', function (): void {
        $dir = ftpFiles(ftpDir(), ['release.zip' => 'zip']);

        $missing = ftpDryRun(['--archive', "$dir/release.zip", "$dir/missing.php"]);
        $none = ftpDryRun(['--archive']);

        expect($missing['code'])->toBe(1);
        Assert::assertStringContainsString("$dir/missing.php is not a file", $missing['output']);
        expect($none['code'])->toBe(1);
        Assert::assertStringContainsString('--archive [<zip>] <script>', $none['output']);
    });

    it('uploads the script alone for a rollback', function (): void {
        $dir = ftpFiles(ftpDir(), ['unpack-abc.php' => '<?php']);

        $commands = ftpCommands(['--archive', "$dir/unpack-abc.php"]);

        expect($commands)->toBe([
            'cls -1 -a "/"',
            'put -O "/public" "'.$dir.'/unpack-abc.php"',
            'quit',
        ]);
    });

    it('refuses to combine two modes', function (): void {
        $dir = ftpFiles(ftpDir(), ['release.zip' => 'zip', 'unpack-abc.php' => '<?php', 'release/.env.local.php' => '<?php']);

        $run = ftpDryRun(['--archive', "$dir/release.zip", "$dir/unpack-abc.php", '--env-only']);

        expect($run['code'])->toBe(1);
        Assert::assertStringContainsString('one of', $run['output']);
    });

    it('prints the usage for a wrong argument and with --help', function (): void {
        $wrong = ftpDryRun(['--mirror']);
        $help = ftpDryRun(['--help']);

        expect($wrong['code'])->toBe(1);
        Assert::assertStringContainsString('unknown argument "--mirror"', $wrong['output']);
        expect($help['code'])->toBe(0);
        Assert::assertStringContainsString('Usage: tools/deploy-ftp.sh [--dry-run] (--archive [<zip>] <script> | --cleanup <name> | --env-only)', $help['output']);
    });

    it('removes the uploaded files with --cleanup, without stopping at a missing file', function (): void {
        $run = ftpDryRun(['--cleanup', 'unpack-abc.php']);

        expect($run['code'])->toBe(0);
        Assert::assertStringNotContainsString('set cmd:fail-exit yes', $run['output']);
        expect(ftpCommands(['--cleanup', 'unpack-abc.php']))->toBe([
            'cls -1 -a "/"',
            'rm "/release.zip"',
            'rm "/public/unpack-abc.php"',
            'quit',
        ]);
    });

    it('uploads the env file alone with --env-only', function (): void {
        $dir = ftpFiles(ftpDir(), ['release/.env.local.php' => '<?php']);

        $commands = ftpCommands(['--env-only'], ['RELEASE_DIR='.$dir.'/release']);

        expect($commands)->toBe([
            'cls -1 -a "/"',
            'put -O "/" "'.$dir.'/release/.env.local.php"',
            'chmod 600 "/.env.local.php"',
            'quit',
        ]);
    });

    it('refuses --env-only without a built release', function (): void {
        $run = ftpDryRun(['--env-only'], ['RELEASE_DIR='.ftpDir()]);

        expect($run['code'])->toBe(1);
        Assert::assertStringContainsString('.env.local.php', $run['output']);
    });

    it('refuses a plain FTP host', function (): void {
        $run = ftpDryRun(['--cleanup', 'unpack-abc.php'], ['FTP_HOST=ftp.example.org']);

        expect($run['code'])->toBe(1);
        Assert::assertStringContainsString('must start with ftp://, ftps:// or sftp://', $run['output']);
    });

    it('prints the usage and exits with 1 without a mode', function (): void {
        $run = ftpDryRun([]);

        expect($run['code'])->toBe(1);
        Assert::assertStringContainsString('Usage:', $run['output']);
    });

    it('refuses a cleanup without a file name', function (): void {
        $run = ftpDryRun(['--cleanup']);

        expect($run['code'])->toBe(1);
        Assert::assertStringContainsString('--cleanup', $run['output']);
    });
});
