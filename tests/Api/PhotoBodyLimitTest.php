<?php

declare(strict_types=1);

use App\Http\PhpBodyLimit;
use App\Tests\ApiTestCase;

/*
 * PHP only, no Python twin: PHP discards a request body over `post_max_size`
 * before the application reads it, and logs a warning. Python's read_jpeg
 * (app/main.py:234-251) measures the body itself and answers 413. The photo
 * routes compare the declared Content-Length with `post_max_size` first
 * (src/Http/PhpBodyLimit.php), so a body PHP would discard answers like a
 * body over the photo limit.
 *
 * The body sent is a valid small JPEG with a declared length of one byte over
 * `post_max_size` of the running PHP: PHP has dropped the real body already
 * when the route runs, so the declared length is all a worker knows. With a
 * `post_max_size` over the photo limit (ddev: 100M) the check of the photo
 * limit refuses this request as well; run with `php -d post_max_size=1M` to
 * exercise the check of PHP's limit alone.
 */

it('extra: a photo over PHP\'s post_max_size answers 413 image too large', function (): void {
    $code = ApiTestCase::createList('Fotos');
    $over = (string) (PhpBodyLimit::bytes((string) ini_get('post_max_size')) + 1);

    $response = ApiTestCase::request('POST', '/photos', [
        'headers' => ['Content-Type' => 'image/jpeg'] + ApiTestCase::h($code),
        'raw' => ApiTestCase::JPEG,
        'server' => ['CONTENT_LENGTH' => $over],
    ]);

    ApiTestCase::assertStatusCode($response, 413);
    ApiTestCase::assertDetail($response, 'image too large');
});
