<?php

declare(strict_types=1);

use App\Http\PhpBodyLimit;
use Symfony\Component\HttpFoundation\Request;

/*
 * PHP only, no Python twin: PHP discards a request body over `post_max_size`
 * before the application reads it; read_jpeg (app/main.py:234-251) measures
 * every body itself. The photo routes compare the declared length with
 * `post_max_size` first (src/Http/PhpBodyLimit.php), so that a too large
 * body answers 413 "image too large" like Python.
 */


describe('PhpBodyLimit', function (): void {
    it('reads the size shorthands of php.ini in bytes, and an empty one as no limit', function (): void {
        expect(PhpBodyLimit::bytes('8M'))->toBe(8 * 1024 * 1024)
            ->and(PhpBodyLimit::bytes('2M'))->toBe(2 * 1024 * 1024)
            ->and(PhpBodyLimit::bytes('512K'))->toBe(512 * 1024)
            ->and(PhpBodyLimit::bytes('1G'))->toBe(1024 * 1024 * 1024)
            ->and(PhpBodyLimit::bytes('8'))->toBe(8)
            ->and(PhpBodyLimit::bytes('0'))->toBe(0)
            ->and(PhpBodyLimit::bytes(''))->toBe(0);
    });

    it('is exceeded by a declared Content-Length over post_max_size, and by nothing else', function (): void {
        $limit = PhpBodyLimit::bytes((string) ini_get('post_max_size'));
        $over = Request::create('/photos', 'POST', [], [], [], ['CONTENT_LENGTH' => (string) ($limit + 1)], 'x');
        $small = Request::create('/photos', 'POST', [], [], [], ['CONTENT_LENGTH' => '3'], 'x');
        $undeclared = Request::create('/photos', 'POST', [], [], [], [], 'x');

        expect(PhpBodyLimit::exceeds($over))->toBe($limit > 0)
            ->and(PhpBodyLimit::exceeds($small))->toBeFalse()
            ->and(PhpBodyLimit::exceeds($undeclared))->toBeFalse();
    });
});
