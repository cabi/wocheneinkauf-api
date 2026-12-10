<?php

declare(strict_types=1);

use App\Tests\E2E\WebPassword;
use PHPUnit\Framework\Assert;

/*
 * tools/build-release.php --env-only (docs/08-deployment.md, "Deployment with
 * GitHub Actions"): writes .env.local.php into an existing release directory
 * and does nothing else. The pipeline needs the mode because its artifact
 * carries no env file. With a password for the web client configured, the mode
 * writes the password file and its rules as well (the second describe block).
 *
 * The script runs as its own PHP process: main() loads vendor/autoload.php,
 * which the test process has loaded already.
 */

const ENV_ONLY_DIR = 'var/env-only-test';

/** Creates a release directory for the test and returns its path. Its vendor/autoload.php is the file the mode needs. */
function envOnlyRelease(bool $withAutoloader, string $appDebug = '0'): string
{
    $dir = dirname(__DIR__, 2).'/'.ENV_ONLY_DIR;
    envOnlyRemove($dir);
    Assert::assertTrue(mkdir($dir, 0775, true), 'the test release directory is created');
    if ($withAutoloader) {
        Assert::assertTrue(mkdir($dir.'/vendor', 0775), 'the vendor directory of the test release is created');
        Assert::assertNotFalse(file_put_contents($dir.'/vendor/autoload.php', "<?php\n// The mode needs the file, not its classes.\n"), 'the autoloader stub of the test release is written');
    }
    $env = <<<ENV
        APP_ENV=prod
        APP_DEBUG=$appDebug
        APP_SECRET=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef
        DATABASE_URL="mysql://user:pass@localhost:3306/db?serverVersion=10.11.19-MariaDB&charset=utf8mb4"
        TRUSTED_PROXIES=
        DEFAULT_URI=https://www.example.org
        WOCHENEINKAUF_API_PREFIX=/
        WOCHENEINKAUF_PRIVACY=on
        WOCHENEINKAUF_OPERATOR=EnvOnlyTest
        WOCHENEINKAUF_CONTACT=env-only@example.org
        WOCHENEINKAUF_SETUP_TOKEN=abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789

        ENV;
    Assert::assertNotFalse(file_put_contents($dir.'/production.env', $env), 'the env file of the test release is written');

    return $dir;
}

/**
 * Runs the build with --env-only on the test release, with the given variable
 * assignments in front of the command, the way the pipeline sets its
 * environment. The output has stdout and stderr.
 *
 * @param list<string> $environment
 *
 * @return array{output: string, code: int}
 */
function runBuild(string $dir, array $environment = []): array
{
    $command = implode(' ', [
        ...$environment,
        escapeshellarg(PHP_BINARY),
        escapeshellarg(dirname(__DIR__, 2).'/tools/build-release.php'),
        '--env-only',
        '--env-file='.escapeshellarg($dir.'/production.env'),
        '--out='.escapeshellarg(ENV_ONLY_DIR),
    ]);
    $lines = [];
    exec($command.' 2>&1', $lines, $code);

    return ['output' => implode("\n", $lines), 'code' => $code];
}

function envOnlyRemove(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }
        Assert::assertTrue($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()), "removed: {$item->getPathname()}");
    }
    Assert::assertTrue(rmdir($dir), "removed: $dir");
}
/**
 * A release directory for the password tests: its public/.htaccess is the one
 * of the repository, which the full build copies unchanged, and its env file
 * names the password file on the server when $passwordFile is not null.
 */
function passwordRelease(?string $passwordFile = '/srv/www/example/.htpasswd'): string
{
    $dir = envOnlyRelease(withAutoloader: true);
    Assert::assertTrue(mkdir($dir.'/public', 0775), 'the document root of the test release is created');
    Assert::assertTrue(copy(dirname(__DIR__, 2).'/public/.htaccess', $dir.'/public/.htaccess'), 'public/.htaccess of the repository is copied');
    if (null !== $passwordFile) {
        Assert::assertNotFalse(file_put_contents($dir.'/production.env', "\nWOCHENEINKAUF_HTPASSWD_FILE=$passwordFile\n", FILE_APPEND), 'the password file is configured in the env file');
    }

    return $dir;
}

/**
 * Runs the build with $htpasswd as the content of the password file, in the environment variable of the pipeline.
 *
 * @return array{output: string, code: int}
 */
function passwordBuild(string $dir, string $htpasswd): array
{
    return runBuild($dir, ['WOCHENEINKAUF_HTPASSWD='.escapeshellarg($htpasswd)]);
}

describe('tools/build-release.php --env-only', function (): void {
    it('writes .env.local.php into the given release directory, readable by its owner only', function (): void {
        $dir = envOnlyRelease(withAutoloader: true);

        $result = runBuild($dir);

        expect($result['code'])->toBe(0, $result['output']);
        $file = $dir.'/.env.local.php';
        Assert::assertFileExists($file);
        Assert::assertSame(0600, fileperms($file) & 0777, 'the mode of the env file');
        $contents = (string) file_get_contents($file);
        Assert::assertStringContainsString('// Generated by tools/build-release.php from production.env', $contents);
        Assert::assertStringContainsString("'APP_ENV' => 'prod',", $contents);
        Assert::assertStringContainsString("'WOCHENEINKAUF_OPERATOR' => 'EnvOnlyTest',", $contents);
        Assert::assertFileDoesNotExist($dir.'/RELEASE', 'no release file is written');
    });

    it('checks the env file like the full build does', function (): void {
        $dir = envOnlyRelease(withAutoloader: true, appDebug: '1');

        $result = runBuild($dir);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: The configuration would make the application refuse to start:', $result['output']);
        Assert::assertStringContainsString('APP_DEBUG must be 0.', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.env.local.php');
    });

    it('refuses a directory without the autoloader of a release', function (): void {
        $dir = envOnlyRelease(withAutoloader: false);

        $result = runBuild($dir);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: vendor/autoload.php is missing', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.env.local.php');
    });
});

describe('tools/build-release.php, password for the web client', function (): void {
    it('writes nothing when no password is configured', function (?string $passwordFile): void {
        $dir = passwordRelease($passwordFile);

        $result = runBuild($dir);

        expect($result['code'])->toBe(0, $result['output']);
        Assert::assertFileExists($dir.'/.env.local.php');
        Assert::assertFileDoesNotExist($dir.'/.htpasswd');
        Assert::assertFileEquals(dirname(__DIR__, 2).'/public/.htaccess', $dir.'/public/.htaccess', 'public/.htaccess is untouched');
        Assert::assertStringNotContainsString('Password file', $result['output']);
    })->with(['absent' => null, 'empty' => '']);

    it('refuses a configured password file without a password', function (): void {
        $dir = passwordRelease();

        $result = runBuild($dir, ['WOCHENEINKAUF_HTPASSWD=']);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: WOCHENEINKAUF_HTPASSWD_FILE is set, but WOCHENEINKAUF_HTPASSWD is empty: the web client would ask for a password nobody has.', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.htpasswd');
        Assert::assertFileEquals(dirname(__DIR__, 2).'/public/.htaccess', $dir.'/public/.htaccess', 'public/.htaccess is untouched');
    });

    it('refuses a password without the path of the file', function (): void {
        $dir = passwordRelease(null);

        $result = passwordBuild($dir, WebPassword::HASH);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: WOCHENEINKAUF_HTPASSWD is set, but WOCHENEINKAUF_HTPASSWD_FILE is empty: the password file would not be used.', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.htpasswd');
    });

    it('refuses a relative path of the password file', function (): void {
        $dir = passwordRelease('srv/www/example/.htpasswd');

        $result = passwordBuild($dir, WebPassword::HASH);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: WOCHENEINKAUF_HTPASSWD_FILE must be an absolute path on the server, got "srv/www/example/.htpasswd".', $result['output']);
    });

    it('refuses a password file inside public/, the document root', function (string $passwordFile): void {
        $dir = passwordRelease($passwordFile);

        $result = passwordBuild($dir, WebPassword::HASH);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: WOCHENEINKAUF_HTPASSWD_FILE must be outside public/, the document root is downloadable.', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.htpasswd');
    })->with([
        '/srv/www/example/public/.htpasswd',
        '/srv/www/example/public',
        '/srv/www/example/public/../public/.htpasswd',
        '/srv/www/example/./public/.htpasswd',
    ]);

    it('refuses content that is not a password file', function (string $htpasswd): void {
        $dir = passwordRelease();

        $result = passwordBuild($dir, $htpasswd);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: WOCHENEINKAUF_HTPASSWD is not a password file: expected lines like USER:HASH from htpasswd -nbB USER PASSWORD.', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.htpasswd');
    })->with([
        'no colon' => 'e2e',
        'no hash' => 'e2e:',
        'a space in the hash' => 'e2e:hash with a space',
        'a comment only' => '# a comment',
        'one bad line' => WebPassword::HASH."\ne2e:hash with a space",
    ]);

    it('writes .htpasswd next to .env.local.php and replaces the grant in public/.htaccess', function (): void {
        $dir = passwordRelease();

        $result = passwordBuild($dir, "\n# a comment\n".WebPassword::HASH."\n\n");

        expect($result['code'])->toBe(0, $result['output']);
        $file = $dir.'/.htpasswd';
        Assert::assertFileExists($file);
        Assert::assertSame(0644, fileperms($file) & 0777, 'the mode of the password file');
        Assert::assertSame("# a comment\n".WebPassword::HASH."\n", (string) file_get_contents($file));
        $htaccess = (string) file_get_contents($dir.'/public/.htaccess');
        Assert::assertStringContainsString('AuthType Basic'."\n".'AuthName "Wocheneinkauf"'."\n".'AuthUserFile "/srv/www/example/.htpasswd"', $htaccess);
        Assert::assertStringContainsString('SetEnvIf Request_URI "^/(healthz|info|words|privacy|lists|list|items|photos|images|events|bundles|bundle|setup)(/|\?|$)" WEK_API_REQUEST', $htaccess);
        Assert::assertStringContainsString('SetEnvIf Request_URI "^/unpack-[0-9a-f]{32}\.php$" WEK_API_REQUEST', $htaccess, 'the one-time script of a deployment needs no password');
        Assert::assertStringContainsString("<RequireAny>\n    Require env WEK_API_REQUEST REDIRECT_WEK_API_REQUEST\n</RequireAny>\n<RequireAny>\n    Require valid-user\n</RequireAny>", $htaccess);
        Assert::assertDoesNotMatchRegularExpression('/^Require all granted$/m', $htaccess, 'the grant is gone');
        // The rules replace the grant line only: everything before and after it stays.
        [$before, $after] = explode("\nRequire all granted\n", (string) file_get_contents(dirname(__DIR__, 2).'/public/.htaccess'));
        Assert::assertTrue(str_starts_with($htaccess, $before."\n") && str_ends_with($htaccess, "\n".$after), 'everything before and after the grant line stays');
        Assert::assertStringContainsString('Password file written: ', $result['output']);
    });

    it('keeps the API prefix in the regular expression of the API paths', function (): void {
        $dir = passwordRelease();
        $envFile = $dir.'/production.env';
        Assert::assertNotFalse(file_put_contents($envFile, str_replace('WOCHENEINKAUF_API_PREFIX=/', 'WOCHENEINKAUF_API_PREFIX=/shop', (string) file_get_contents($envFile))));

        $result = passwordBuild($dir, WebPassword::HASH);

        expect($result['code'])->toBe(0, $result['output']);
        Assert::assertStringContainsString('SetEnvIf Request_URI "^('.preg_quote('/shop', '~').')?/(healthz|', (string) file_get_contents($dir.'/public/.htaccess'));
        Assert::assertStringContainsString('SetEnvIf Request_URI "^('.preg_quote('/shop', '~').')?/unpack-[0-9a-f]{32}\.php$" WEK_API_REQUEST', (string) file_get_contents($dir.'/public/.htaccess'));
    });

    it('replaces the block of an earlier run instead of adding a second one', function (): void {
        $dir = passwordRelease();
        expect(passwordBuild($dir, WebPassword::HASH)['code'])->toBe(0);
        $first = (string) file_get_contents($dir.'/public/.htaccess');
        $envFile = $dir.'/production.env';
        Assert::assertNotFalse(file_put_contents($envFile, str_replace('/srv/www/example/.htpasswd', '/srv/www/other/.htpasswd', (string) file_get_contents($envFile))));

        $result = passwordBuild($dir, 'other:hash');

        expect($result['code'])->toBe(0, $result['output']);
        $second = (string) file_get_contents($dir.'/public/.htaccess');
        Assert::assertSame(1, substr_count($second, 'AuthUserFile '), 'one block');
        Assert::assertSame($first, str_replace('/srv/www/other/.htpasswd', '/srv/www/example/.htpasswd', $second), 'the block is replaced, the rest stays');
        Assert::assertSame("other:hash\n", (string) file_get_contents($dir.'/.htpasswd'));
    });

    it('refuses a public/.htaccess without exactly one grant line', function (): void {
        $dir = passwordRelease();
        Assert::assertNotFalse(file_put_contents($dir.'/public/.htaccess', "# No grant line.\n"));

        $result = passwordBuild($dir, WebPassword::HASH);

        expect($result['code'])->toBe(1);
        Assert::assertStringContainsString('build-release: Expected exactly one "Require all granted" line in ', $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.htpasswd', 'the password file is written only after every check');
    });
});

describe('tools/build-release.php, images directory', function (): void {
    it('refuses an images directory inside a directory that a deployment replaces', function (string $inside, string $form): void {
        $dir = envOnlyRelease(withAutoloader: true);
        $images = 'absolute' === $form ? "$dir/$inside/images" : "%kernel.project_dir%/$inside/images";
        Assert::assertNotFalse(file_put_contents($dir.'/production.env', "WOCHENEINKAUF_IMAGES=$images\n", FILE_APPEND), 'the images directory is configured in the env file');

        $result = runBuild($dir);

        expect($result['code'])->toBe(1, $result['output']);
        Assert::assertStringContainsString("build-release: WOCHENEINKAUF_IMAGES points into $inside/, which a deployment replaces; use a directory under var/.", $result['output']);
        Assert::assertFileDoesNotExist($dir.'/.env.local.php');
    })->with([
        'public, absolute' => ['public', 'absolute'],
        'vendor, placeholder' => ['vendor', 'placeholder'],
        'src, placeholder' => ['src', 'placeholder'],
        'app, placeholder' => ['app', 'placeholder'],
        'bin, placeholder' => ['bin', 'placeholder'],
        'config, placeholder' => ['config', 'placeholder'],
    ]);

    it('accepts an images directory under var/, and the default', function (string $images): void {
        $dir = envOnlyRelease(withAutoloader: true);
        if ('' !== $images) {
            Assert::assertNotFalse(file_put_contents($dir.'/production.env', "WOCHENEINKAUF_IMAGES=$images\n", FILE_APPEND), 'the images directory is configured in the env file');
        }

        $result = runBuild($dir);

        expect($result['code'])->toBe(0, $result['output']);
        Assert::assertFileExists($dir.'/.env.local.php');
    })->with(['placeholder' => '%kernel.project_dir%/var/images', 'default' => '']);
});
afterEach(function (): void {
    envOnlyRemove(dirname(__DIR__, 2).'/'.ENV_ONLY_DIR);
});
