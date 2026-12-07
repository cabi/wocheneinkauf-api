<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * The limit PHP itself puts on a request body: `post_max_size`. PHP discards a
 * body over it before the application reads it (and logs a warning), so the
 * application never gets the chance to refuse it properly. Python's server has
 * no such limit: read_jpeg (app/main.py:234-251) measures every body itself
 * and answers 413. The photo routes check this limit first and answer 413 too.
 */
final class PhpBodyLimit
{
    /** Whether the body PHP received is over `post_max_size`, going by the declared Content-Length. A limit of 0 means no limit. */
    public static function exceeds(Request $request): bool
    {
        $limit = self::bytes((string) ini_get('post_max_size'));
        if ($limit <= 0) {
            return false;
        }

        $declared = $request->headers->get('Content-Length');

        return $declared !== null && ctype_digit($declared) && (int) $declared > $limit;
    }

    /** A size shorthand of php.ini ("8M", "2G", "512K", "0" for no limit) in bytes. */
    public static function bytes(string $shorthand): int
    {
        return trim($shorthand) === '' ? 0 : ini_parse_quantity($shorthand);
    }
}
