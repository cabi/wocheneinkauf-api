<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/*
 * PHP only, no Python twin: the composer.json of the release, written by
 * tools/build-release.php (ReleaseTree::releaseComposerJson()).
 *
 * Composer names the classes of an autoloader ComposerAutoloaderInit<SUFFIX>
 * and ComposerStaticInit<SUFFIX>. Without "config.autoloader-suffix" the suffix
 * is the content hash of composer.lock, so a fresh vendor/ directory and the
 * vendor/ directory of the release, both installed from the same
 * composer.lock, get the same class names. tools/build-release.php loads both
 * autoloaders in one process, and the build failed with "Cannot redeclare
 * class ComposerAutoloaderInit...". The composer.json of the release fixes the
 * suffix to a value of its own.
 */

require_once dirname(__DIR__, 2).'/tools/build-release.php';

/** @return array<mixed, mixed> */
function releaseJsonDecode(string $json): array
{
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($decoded, 'the JSON holds an object');

    return $decoded;
}

describe('composer.json of the release', function (): void {
    it('fixes the autoloader suffix to a value other than the content hash of composer.lock', function (): void {
        $projectDir = dirname(__DIR__, 2);
        $lock = releaseJsonDecode((string) file_get_contents($projectDir.'/composer.lock'));

        $release = releaseJsonDecode(ReleaseTree::releaseComposerJson($projectDir.'/composer.json'));
        $config = $release['config'];
        Assert::assertIsArray($config, '"config" holds an object');
        $suffix = $config['autoloader-suffix'];
        Assert::assertIsString($suffix, '"autoloader-suffix" holds a string');

        Assert::assertNotSame('', $suffix);
        Assert::assertNotSame($lock['content-hash'], $suffix, 'the suffix is not the one Composer would use without it');
    });

    it('keeps every other setting of composer.json', function (): void {
        $projectDir = dirname(__DIR__, 2);
        $original = releaseJsonDecode((string) file_get_contents($projectDir.'/composer.json'));

        $release = releaseJsonDecode(ReleaseTree::releaseComposerJson($projectDir.'/composer.json'));
        $config = $release['config'];
        Assert::assertIsArray($config, '"config" holds an object');
        unset($config['autoloader-suffix']);

        expect($config)->toBe($original['config'])
            ->and(array_diff_key($release, ['config' => true]))->toBe(array_diff_key($original, ['config' => true]));
    });
});
