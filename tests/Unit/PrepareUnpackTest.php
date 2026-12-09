<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

const PREPARE_TOKEN = '0123456789abcdef0123456789abcdef';

function prepareRemove(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_dir($path)) {
        $names = scandir($path);
        foreach (array_diff(false === $names ? [] : $names, ['.', '..']) as $name) {
            prepareRemove($path.'/'.$name);
        }
        rmdir($path);

        return;
    }
    unlink($path);
}
/**
 * Runs tools/prepare-unpack.php and returns [output, code].
 *
 * @param list<string> $arguments
 *
 * @return array{string, int}
 */
function prepareRun(array $arguments, string $token = PREPARE_TOKEN): array
{
    $command = implode(' ', [
        'WOCHENEINKAUF_DEPLOY_TOKEN='.escapeshellarg($token),
        escapeshellarg(PHP_BINARY),
        escapeshellarg(dirname(__DIR__, 2).'/tools/prepare-unpack.php'),
        ...array_map('escapeshellarg', $arguments),
    ]);
    $lines = [];
    exec($command.' 2>&1', $lines, $code);

    return [implode("\n", $lines), $code];
}

function prepareDir(): string
{
    return sys_get_temp_dir().'/wek-prepare-'.bin2hex(random_bytes(4));
}

function prepareConstant(string $script, string $name): string
{
    $content = file_get_contents($script);
    Assert::assertNotFalse($content);
    Assert::assertSame(1, preg_match('/public const '.$name." = '([^']*)';/", $content, $match), "$name not found in $script");

    return $match[1];
}

describe('prepare-unpack script', function (): void {
    afterEach(function (): void {
        $dirs = glob(sys_get_temp_dir().'/wek-prepare-*');
        foreach (false === $dirs ? [] : $dirs as $dir) {
            prepareRemove($dir);
        }
    });

    it('fills the token hash and the archive checksum into a copy of the unpack script', function (): void {
        $dir = prepareDir();
        mkdir($dir);
        file_put_contents("$dir/release.zip", 'archive');
        $target = "$dir/unpack-0123456789abcdef0123456789abcdef.php";

        [$output, $code] = prepareRun([$target, "$dir/release.zip"]);

        expect($code)->toBe(0);
        expect($output)->toBe(json_encode(['file' => $target, 'name' => 'unpack-0123456789abcdef0123456789abcdef.php']));
        Assert::assertFileExists($target);
        expect(sprintf('%04o', fileperms($target) & 0777))->toBe('0600');
        expect(prepareConstant($target, 'TOKEN_HASH'))->toBe(hash('sha256', PREPARE_TOKEN));
        expect(prepareConstant($target, 'ARCHIVE_SHA256'))->toBe(hash('sha256', 'archive'));
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/tools/unpack.php');
        $expected = str_replace(['__TOKEN_HASH__', '__ARCHIVE_SHA256__'], [hash('sha256', PREPARE_TOKEN), hash('sha256', 'archive')], $source);
        Assert::assertStringContainsString($expected, (string) file_get_contents($target));
        Assert::assertStringNotContainsString(PREPARE_TOKEN, (string) file_get_contents($target));
        expect(prepareConstant(dirname(__DIR__, 2).'/tools/unpack.php', 'TOKEN_HASH'))->toBe('__TOKEN_HASH__');
    });

    it('fills an empty checksum without an archive: the rollback script', function (): void {
        $dir = prepareDir();
        mkdir($dir);
        $target = "$dir/unpack-rollback.php";

        [$output, $code] = prepareRun([$target]);

        expect($code)->toBe(0);
        expect(json_decode($output, true))->toBe(['file' => $target, 'name' => 'unpack-rollback.php']);
        expect(prepareConstant($target, 'TOKEN_HASH'))->toBe(hash('sha256', PREPARE_TOKEN));
        expect(prepareConstant($target, 'ARCHIVE_SHA256'))->toBe('');
    });

    it('refuses to overwrite an existing target', function (): void {
        $dir = prepareDir();
        mkdir($dir);
        file_put_contents("$dir/unpack-existing.php", 'keep');

        [$output, $code] = prepareRun(["$dir/unpack-existing.php"]);

        expect($code)->toBe(1);
        Assert::assertStringContainsString('exists', $output);
        Assert::assertStringContainsString("$dir/unpack-existing.php", $output);
        expect((string) file_get_contents("$dir/unpack-existing.php"))->toBe('keep');
    });

    it('refuses to run without a deployment token', function (): void {
        $dir = prepareDir();
        mkdir($dir);

        [$output, $code] = prepareRun(["$dir/unpack-no-token.php"], '');

        expect($code)->toBe(1);
        Assert::assertStringContainsString('WOCHENEINKAUF_DEPLOY_TOKEN', $output);
        Assert::assertFileDoesNotExist("$dir/unpack-no-token.php");
    });

    it('refuses a missing archive and a wrong number of arguments', function (): void {
        $dir = prepareDir();
        mkdir($dir);

        [$missingOutput, $missingCode] = prepareRun(["$dir/a.php", "$dir/missing.zip"]);
        [$usageOutput, $usageCode] = prepareRun([]);

        expect($missingCode)->toBe(1);
        Assert::assertStringContainsString('missing.zip', $missingOutput);
        expect($usageCode)->toBe(1);
        Assert::assertStringContainsString('Usage: tools/prepare-unpack.php', $usageOutput);
        Assert::assertFileDoesNotExist("$dir/a.php");
    });

    it('refuses a target whose directory does not exist', function (): void {
        $dir = prepareDir();

        [$output, $code] = prepareRun(["$dir/missing/unpack.php"]);

        expect($code)->toBe(1);
        Assert::assertStringContainsString('directory', $output);
        Assert::assertFileDoesNotExist("$dir/missing/unpack.php");
    });
});
