<?php

declare(strict_types=1);

use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;

/*
 * GET /images/{name} with a Range header and with conditional headers: the
 * answers of the Starlette FileResponse that app/main.py get_image returns
 * (app/main.py:622, starlette/responses.py). FileResponse answers a Range
 * header with 206, 400 or 416. It does not look at If-None-Match and
 * If-Modified-Since, which only StaticFiles answers, so the image is sent
 * again. The expected values come from a probe of the Python app; this file
 * has no pytest twin.
 */

/** A photo of a fresh list, and GET /images/{name} for it with more headers. */
final class ImageConditionalHelpers
{
    /** @return array{code: string, name: string} */
    public static function photo(): array
    {
        $code = ApiTestCase::createList();
        $created = ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code)['created'] ?? null;
        $item = \is_array($created) ? ($created[0] ?? null) : null;
        $photo = \is_array($item) ? ($item['photo'] ?? null) : null;
        $name = \is_array($photo) ? ($photo['name'] ?? null) : null;
        ApiTestCase::assertIsString($name);

        return ['code' => $code, 'name' => $name];
    }

    /**
     * @param array{code: string, name: string} $photo
     * @param array<string, string> $headers
     */
    public static function get(array $photo, array $headers = []): ApiResponse
    {
        return ApiTestCase::request('GET', '/images/'.$photo['name'], ['headers' => ApiTestCase::h($photo['code']) + $headers]);
    }
}

describe('app/main.py get_image', function (): void {
    it('sends the headers of a Starlette FileResponse', function (): void {
        $response = ImageConditionalHelpers::get(ImageConditionalHelpers::photo());

        expect($response->status)->toBe(200)
            ->and($response->raw)->toBe(ApiTestCase::JPEG)
            ->and($response->headers['content-type'] ?? null)->toBe('image/jpeg')
            ->and($response->headers['cache-control'] ?? null)->toBe('no-store')
            ->and($response->headers['accept-ranges'] ?? null)->toBe('bytes')
            ->and($response->headers['content-length'] ?? null)->toBe((string) \strlen(ApiTestCase::JPEG))
            ->and($response->headers['etag'] ?? null)->toMatch('/^"[0-9a-f]{32}"$/')
            ->and($response->headers['last-modified'] ?? null)
            ->toMatch('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2} GMT$/')
            // PHP only: nosniff, which Starlette does not send.
            ->and($response->headers['x-content-type-options'] ?? null)->toBe('nosniff');
    });

    it('sends the whole file although If-None-Match and If-Modified-Since ask for 304', function (): void {
        $photo = ImageConditionalHelpers::photo();
        $full = ImageConditionalHelpers::get($photo);

        $etag = $full->headers['etag'] ?? null;
        $lastModified = $full->headers['last-modified'] ?? null;
        // Date is the answer's wall-clock time and may differ by a second between two requests.
        $stable = static fn (array $headers): array => \array_diff_key($headers, ['date' => '']);
        ApiTestCase::assertIsString($etag);
        ApiTestCase::assertIsString($lastModified);
        foreach ([
            ['If-None-Match' => $etag],
            ['If-None-Match' => '*'],
            ['If-Modified-Since' => $lastModified],
            ['If-Modified-Since' => 'Fri, 01 Jan 2100 00:00:00 GMT'],
        ] as $headers) {
            $response = ImageConditionalHelpers::get($photo, $headers);

            expect($response->status)->toBe(200)
                ->and($response->raw)->toBe(ApiTestCase::JPEG)
                ->and($stable($response->headers))->toEqual($stable($full->headers));
        }
    });

    it('answers a Range header with the part of the file', function (): void {
        $photo = ImageConditionalHelpers::photo();
        $full = ImageConditionalHelpers::get($photo);
        $size = (string) \strlen(ApiTestCase::JPEG);

        // Range => the Content-Range of the answer and the bytes sent
        $cases = [
            'bytes=0-3' => ['bytes 0-3/'.$size, "\xff\xd8\xff\xe0"],
            'bytes=-4' => ['bytes '.($size - 4).'-'.($size - 1).'/'.$size, "\0\0\0\0"],
            'bytes=60-70' => ['bytes 60-70/'.$size, "\0\0\0\0\0\0\0\0\0\0\0"],
            'BYTES=0-3' => ['bytes 0-3/'.$size, "\xff\xd8\xff\xe0"],
            ' bytes = 0-3' => ['bytes 0-3/'.$size, "\xff\xd8\xff\xe0"],
            'bytes= +0-3' => ['bytes 0-3/'.$size, "\xff\xd8\xff\xe0"],
            'bytes=0-3,4-7' => ['bytes 0-7/'.$size, "\xff\xd8\xff\xe0\0\0\0\0"],
            'bytes=0-1,' => ['bytes 0-1/'.$size, "\xff\xd8"],
            'bytes=0-1,junk' => ['bytes 0-1/'.$size, "\xff\xd8"],
        ];
        foreach ($cases as $range => [$contentRange, $bytes]) {
            $response = ImageConditionalHelpers::get($photo, ['Range' => $range]);

            expect($response->status)->toBe(206)
                ->and($response->raw)->toBe($bytes)
                ->and($response->headers['content-range'] ?? null)->toBe($contentRange)
                ->and($response->headers['content-length'] ?? null)->toBe((string) \strlen($bytes))
                ->and($response->headers['content-type'] ?? null)->toBe('image/jpeg')
                ->and($response->headers['etag'] ?? null)->toBe($full->headers['etag'] ?? null)
                ->and($response->headers['last-modified'] ?? null)->toBe($full->headers['last-modified'] ?? null)
                ->and($response->headers['cache-control'] ?? null)->toBe('no-store');
        }
    });

    it('sends the whole file for more ranges than FileResponse reads', function (): void {
        $photo = ImageConditionalHelpers::photo();
        $many = 'bytes='.implode(',', array_map(static fn (int $i): string => "$i-$i", range(0, 100)));
        $response = ImageConditionalHelpers::get($photo, ['Range' => $many]);

        expect($response->status)->toBe(200)
            ->and($response->raw)->toBe(ApiTestCase::JPEG)
            ->and(\array_key_exists('content-range', $response->headers))->toBeFalse();
    });

    it('answers a range outside the file with 416 and no body', function (): void {
        $photo = ImageConditionalHelpers::photo();
        $size = \strlen(ApiTestCase::JPEG);

        foreach (['bytes=999999-', "bytes=$size-", 'bytes=-0'] as $range) {
            $response = ImageConditionalHelpers::get($photo, ['Range' => $range]);

            expect($response->status)->toBe(416)
                ->and($response->raw)->toBe('')
                ->and($response->headers['content-range'] ?? null)->toBe("bytes */$size")
                ->and($response->headers['content-length'] ?? null)->toBe('0')
                ->and($response->headers['content-type'] ?? null)->toBe('text/plain; charset=utf-8')
                ->and($response->headers['cache-control'] ?? null)->toBe('no-store')
                ->and(\array_key_exists('etag', $response->headers))->toBeFalse()
                ->and(\array_key_exists('accept-ranges', $response->headers))->toBeFalse();
        }
    });

    it('answers a malformed Range header with 400 and the text of FileResponse', function (): void {
        $photo = ImageConditionalHelpers::photo();

        foreach ([
            'bytes' => 'Malformed range header.',
            'items=0-3' => 'Only support bytes range',
            'bytes=junk' => 'Range header: range must be requested',
            'bytes=5-2' => 'Range header: start must be less than end',
            'bytes=0-1,5-2' => 'Range header: start must be less than end',
        ] as $range => $text) {
            $response = ImageConditionalHelpers::get($photo, ['Range' => $range]);

            expect($response->status)->toBe(400)
                ->and($response->raw)->toBe($text)
                ->and($response->headers['content-length'] ?? null)->toBe((string) \strlen($text))
                ->and($response->headers['content-type'] ?? null)->toBe('text/plain; charset=utf-8')
                ->and($response->headers['cache-control'] ?? null)->toBe('no-store')
                ->and(\array_key_exists('content-range', $response->headers))->toBeFalse()
                ->and(\array_key_exists('etag', $response->headers))->toBeFalse();
        }
    });

    it('uses the range only when If-Range names the file as it is now', function (): void {
        $photo = ImageConditionalHelpers::photo();
        $full = ImageConditionalHelpers::get($photo);
        $etag = $full->headers['etag'] ?? null;
        $lastModified = $full->headers['last-modified'] ?? null;
        ApiTestCase::assertIsString($etag);
        ApiTestCase::assertIsString($lastModified);

        foreach ([[$etag, 206], [$lastModified, 206], ['"x"', 200], ["W/$etag", 200]] as [$ifRange, $status]) {
            $response = ImageConditionalHelpers::get($photo, ['If-Range' => $ifRange, 'Range' => 'bytes=0-3']);

            expect($response->status)->toBe($status)
                ->and($response->raw)->toBe(206 === $status ? "\xff\xd8\xff\xe0" : ApiTestCase::JPEG);
        }
    });

    it('sends several ranges as multipart/byteranges', function (): void {
        $photo = ImageConditionalHelpers::photo();
        $size = \strlen(ApiTestCase::JPEG);
        $response = ImageConditionalHelpers::get($photo, ['Range' => 'bytes=0-3,8-11']);
        $contentType = $response->headers['content-type'] ?? '';

        expect($response->status)->toBe(206)
            ->and($contentType)->toMatch('/^multipart\/byteranges; boundary=[0-9a-f]{26}$/');
        $boundary = \substr($contentType, -26);

        $body = "--$boundary\r\nContent-Type: image/jpeg\r\nContent-Range: bytes 0-3/$size\r\n\r\n\xff\xd8\xff\xe0\r\n"
            ."--$boundary\r\nContent-Type: image/jpeg\r\nContent-Range: bytes 8-11/$size\r\n\r\n\0\0\0\0\r\n"
            ."--$boundary--";

        expect($response->raw)->toBe($body)
            ->and($response->headers['content-length'] ?? null)->toBe((string) \strlen($body))
            ->and(\array_key_exists('content-range', $response->headers))->toBeFalse();
    });
});
