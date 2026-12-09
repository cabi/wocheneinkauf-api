#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Prepares the unpack script of one deployment: copies tools/unpack.php to
 * the given file and fills in the sha256 of the deployment token and, for a
 * deployment, the sha256 of the release archive. Without an archive the
 * copy can only roll back.
 *
 *   WOCHENEINKAUF_DEPLOY_TOKEN=<token> php tools/prepare-unpack.php <target-file> [<archive>]
 *
 * Prints {"file": "<target-file>", "name": "<basename>"}. The workflow
 * uploads the copy under its name into public/ of the installation, next to
 * the archive. The token itself is neither printed nor written.
 *
 * docs/08-deployment.md, section "Deployment with GitHub Actions".
 */

final class PrepareUnpack
{
    private const SOURCE = '/tools/unpack.php';
    private const MODE = 0600;

    /** @param list<string> $args */
    public static function main(array $args, string $root): int
    {
        $problem = self::problem($args);
        if (null !== $problem) {
            fwrite(STDERR, "prepare-unpack: $problem\n");

            return 1;
        }

        $target = $args[0] ?? '';
        $checksum = isset($args[1]) ? (string) hash_file('sha256', $args[1]) : '';
        $script = str_replace(
            ['__TOKEN_HASH__', '__ARCHIVE_SHA256__'],
            [hash('sha256', (string) self::token()), $checksum],
            (string) file_get_contents($root.self::SOURCE),
        );
        if (false === file_put_contents($target, $script)) {
            fwrite(STDERR, "prepare-unpack: cannot write $target\n");

            return 1;
        }
        chmod($target, self::MODE);
        echo json_encode(['file' => $target, 'name' => basename($target)]), "\n";

        return 0;
    }

    /** @return string|null the token, or null when it is not set */
    private static function token(): ?string
    {
        $token = getenv('WOCHENEINKAUF_DEPLOY_TOKEN');

        return false === $token || '' === $token ? null : $token;
    }

    /**
     * @param list<string> $args
     * @return string|null what is wrong with the call, null when it is usable
     */
    private static function problem(array $args): ?string
    {
        $target = $args[0] ?? null;

        return match (true) {
            null === self::token() => 'WOCHENEINKAUF_DEPLOY_TOKEN is not set',
            null === $target || count($args) > 2 => 'Usage: tools/prepare-unpack.php <target-file> [<archive>], with WOCHENEINKAUF_DEPLOY_TOKEN in the environment',
            !is_dir(dirname($target)) => "the directory of $target does not exist",
            file_exists($target) => "$target exists; give the script a new name",
            isset($args[1]) && !is_file($args[1]) => "the archive $args[1] does not exist",
            default => null,
        };
    }
}

exit(PrepareUnpack::main(array_slice($argv, 1), dirname(__DIR__)));
