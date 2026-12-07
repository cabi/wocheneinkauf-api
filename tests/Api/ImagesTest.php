<?php

declare(strict_types=1);

use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;

/**
 * GET /images/{name} with the two pytest functions of the Python API that
 * drive it end to end. Every test is the port of one pytest function:
     *
 * - test_photos:278
 * - test_thumbnail:380
     *
 * The pytest helpers map to ImagesTestHelpers: `upload` is upload(),
 * `get_list` is getList() and `list_id_of` is listId(). Paths that Python
 * builds with `store.image_path()` follow plan decision 13 instead:
 * `{WOCHENEINKAUF_IMAGES}/{list_id}/{name}`.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class ImagesTestHelpers
{
    /** THUMB from test_api.py: a JPEG signature followed by 50 filler bytes. */
    public static function thumb(): string
    {
        return "\xff\xd8\xff\xdb".str_repeat("\x01", 50);
    }

    /**
     * `upload()` from test_api.py: POST /photos with the shared JPEG sample.
     *
     * @return array<string, mixed>
     */
    public static function upload(string $code, string $text = ''): array
    {
        return ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => $text]);
    }

    /**
     * `get_list()` from test_api.py: the body of GET /list.
     *
     * @return array<string, mixed>
     */
    public static function getList(string $code): array
    {
        $response = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 200);

        return $response->json;
    }

    /** PUT /photos/{id}/thumb with a raw body and, when given, a Content-Type. */
    public static function putThumb(string $code, int $photoId, string $bytes, ?string $contentType = null): ApiResponse
    {
        $headers = ApiTestCase::h($code);
        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }

        return ApiTestCase::request('PUT', "/photos/$photoId/thumb", ['raw' => $bytes, 'headers' => $headers]);
    }

    /**
     * GET /images/{name} with the list code as the only credential.
     *
     * @param array<string, scalar|null> $query
     */
    public static function image(string $code, string $name, array $query = []): ApiResponse
    {
        return ApiTestCase::request('GET', "/images/$name", ['query' => $query, 'headers' => ApiTestCase::h($code)]);
    }

    /**
     * Every element of a decoded JSON list, each one checked to be an object.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function objects(mixed $list): array
    {
        if (!\is_array($list)) {
            ApiTestCase::fail('Expected a list in the decoded body, got '.get_debug_type($list));
        }

        return array_map(self::object(...), array_values($list));
    }

    /**
     * One object of a decoded JSON body.
     *
     * @return array<string, mixed>
     */
    public static function object(mixed $value): array
    {
        if (!\is_array($value)) {
            ApiTestCase::fail('Expected an object in the decoded body, got '.get_debug_type($value));
        }

        $object = [];
        foreach ($value as $key => $member) {
            ApiTestCase::assertIsString($key);
            $object[$key] = $member;
        }

        return $object;
    }

    /**
     * The `photo` object of an item: `{id, name, thumb}`.
     *
     * @param array<string, mixed> $item
     * @return array{id: int, name: string, thumb: bool}
     */
    public static function photo(array $item): array
    {
        $photo = self::object($item['photo'] ?? null);
        $id = $photo['id'] ?? null;
        ApiTestCase::assertIsInt($id);
        $name = $photo['name'] ?? null;
        ApiTestCase::assertIsString($name);
        $thumb = $photo['thumb'] ?? null;
        ApiTestCase::assertIsBool($thumb);

        return ['id' => $id, 'name' => $name, 'thumb' => $thumb];
    }

    /** One response header, checked to exist (`r.headers[name]` in Python). */
    public static function header(ApiResponse $response, string $name): string
    {
        $value = $response->headers[$name] ?? null;
        ApiTestCase::assertIsString($value, "Expected the header $name");

        return $value;
    }

    /**
     * `list_id_of()` from test_api.py: the row id of a list, looked up by the
     * sha256 hash of its normalized code. Codes the server hands out are
     * normalized, so only the dashes go.
     */
    public static function listId(string $code): int
    {
        $id = ApiTestCase::secondConnection()->fetchOne(
            'SELECT id FROM lists WHERE key_hash = ?',
            [hash('sha256', str_replace('-', '', $code))],
        );
        ApiTestCase::assertIsInt($id);

        return $id;
    }

    /** The image directory of the test run (`tmp_path / "images"` in Python). */
    public static function imagesDir(): string
    {
        $dir = $_ENV['WOCHENEINKAUF_IMAGES'] ?? null;
        ApiTestCase::assertIsString($dir);

        return rtrim($dir, '/');
    }

    /** `store.image_path(list_id, name)`: the full image on disk. */
    public static function imagePath(string $code, string $name): string
    {
        return self::imagesDir().'/'.self::listId($code).'/'.$name;
    }

    /**
     * The names in the image directory of a list, sorted
     * (`sorted(p.name for p in store.image_path(...).parent.iterdir())`).
     *
     * @return array<int, string>
     */
    public static function files(string $code): array
    {
        $dir = self::imagesDir().'/'.self::listId($code);
        $entries = scandir($dir);
        if ($entries === false) {
            ApiTestCase::fail("Expected the image directory $dir of the list");
        }

        $files = array_values(array_diff($entries, ['.', '..']));
        sort($files);

        return $files;
    }
}

describe('test_api.py', function (): void {
    it('test_photos — POST /photos stores a JPEG that GET /images/{name} serves again, and rejects non-JPEG or oversized bodies', function (): void {
        $code = ApiTestCase::createList();

        $response = ApiTestCase::request('POST', '/photos', [
            'raw' => ApiTestCase::JPEG,
            'query' => ['text' => 'Lasagne', 'author' => 'Ben'],
            'headers' => ApiTestCase::h($code) + ['Content-Type' => 'image/jpeg'],
        ]);
        ApiTestCase::assertSame(200, $response->status, $response->raw);
        $body = $response->json;
        expect($body['skipped'] ?? null)->toBe(0)
            ->and($body['photo_limit_reached'] ?? null)->toBeFalse();
        $item = ImagesTestHelpers::objects($body['created'] ?? null)[0];
        expect($item['text'] ?? null)->toBe('Lasagne')
            ->and($item['author'] ?? null)->toBe('Ben');
        $photo = ImagesTestHelpers::photo($item);
        ApiTestCase::assertSame(['id' => $photo['id'], 'name' => $photo['name'], 'thumb' => false], $item['photo']);

        $response = ImagesTestHelpers::image($code, $photo['name']);
        ApiTestCase::assertSame(ApiTestCase::JPEG, $response->raw);
        expect(ImagesTestHelpers::header($response, 'content-type'))->toBe('image/jpeg');
        expect(ImagesTestHelpers::header($response, 'cache-control'))->toBe('no-store');

        // not remembered: not in the library
        ApiTestCase::assertSame([], ImagesTestHelpers::getList($code)['photos'] ?? null);

        // httpx removes the "../" segments before it sends the first path;
        // the router here gets the path as written
        foreach (['/images/../../etc/passwd', '/images/'.str_repeat('0', 32).'.jpg'] as $uri) {
            $response = ApiTestCase::request('GET', $uri, ['headers' => ApiTestCase::h($code)]);
            ApiTestCase::assertSame(404, $response->status, $uri);
        }

        $response = ApiTestCase::request('POST', '/photos', ['raw' => 'GIF89a', 'headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertSame(415, $response->status);

        // httpx declares the length of the body, so the cap is hit before the body is read
        $oversized = ApiTestCase::JPEG.str_repeat("\0", 5 * 1024 * 1024);
        $response = ApiTestCase::request('POST', '/photos', [
            'raw' => $oversized,
            'headers' => ApiTestCase::h($code) + ['Content-Length' => (string) \strlen($oversized)],
        ]);
        ApiTestCase::assertSame(413, $response->status);

        // deleting the item only orphans the photo; cleanup removes it later
        $path = ImagesTestHelpers::imagePath($code, $photo['name']);
        expect(is_file($path))->toBeTrue();
        $itemId = $item['id'] ?? null;
        ApiTestCase::assertIsInt($itemId);
        $response = ApiTestCase::request('DELETE', "/items/$itemId", ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 200);
        expect(is_file($path))->toBeTrue();
    });

    it('test_thumbnail — PUT /photos/{id}/thumb stores the thumbnail that GET /images/{name}?size=thumb serves', function (): void {
        $code = ApiTestCase::createList();
        $item = ImagesTestHelpers::objects(ImagesTestHelpers::upload($code, 'Brot')['created'] ?? null)[0];
        $photo = ImagesTestHelpers::photo($item);
        $pid = $photo['id'];
        $name = $photo['name'];
        $thumb = ImagesTestHelpers::thumb();

        // no thumbnail yet: size=thumb serves the full image, not cached for good
        $response = ImagesTestHelpers::image($code, $name, ['size' => 'thumb']);
        ApiTestCase::assertSame(ApiTestCase::JPEG, $response->raw);
        expect(ImagesTestHelpers::header($response, 'cache-control'))->not->toContain('immutable');

        $response = ImagesTestHelpers::putThumb($code, $pid, 'GIF89a');
        ApiTestCase::assertSame(415, $response->status);

        // no declared length here: the cap is hit while the body is read
        $response = ImagesTestHelpers::putThumb($code, $pid, $thumb.str_repeat("\0", 200 * 1024));
        ApiTestCase::assertSame(413, $response->status);

        $response = ImagesTestHelpers::putThumb($code, 99999, $thumb);
        ApiTestCase::assertSame(404, $response->status);
        ApiTestCase::assertDetail($response, 'photo not found');

        $response = ImagesTestHelpers::putThumb($code, $pid, $thumb, 'image/jpeg');
        ApiTestCase::assertSame(200, $response->status);
        ApiTestCase::assertSame(['ok' => true, 'revision' => 2], $response->json);

        $response = ImagesTestHelpers::putThumb($code, $pid, $thumb);
        ApiTestCase::assertSame(409, $response->status);

        $response = ImagesTestHelpers::image($code, $name, ['size' => 'thumb']);
        ApiTestCase::assertSame($thumb, $response->raw);
        expect(ImagesTestHelpers::header($response, 'content-type'))->toBe('image/jpeg');
        expect(ImagesTestHelpers::header($response, 'cache-control'))->toBe('no-store');

        $response = ImagesTestHelpers::image($code, $name);
        ApiTestCase::assertSame(ApiTestCase::JPEG, $response->raw);

        $response = ImagesTestHelpers::image($code, $name, ['size' => 'huge']);
        ApiTestCase::assertSame(400, $response->status);

        $items = ImagesTestHelpers::objects(ImagesTestHelpers::getList($code)['items'] ?? null);
        expect(ImagesTestHelpers::photo($items[0])['thumb'])->toBeTrue();

        // the thumbnail file itself is not addressable by name
        $thumbName = str_replace('.jpg', '.thumb.jpg', $name);
        $response = ImagesTestHelpers::image($code, $thumbName);
        ApiTestCase::assertSame(404, $response->status);

        // no temp files left behind
        ApiTestCase::assertSame([$name, $thumbName], ImagesTestHelpers::files($code));
    });

    it('extra: every image response carries X-Content-Type-Options: nosniff', function (): void {
        $code = ApiTestCase::createList();
        $item = ImagesTestHelpers::objects(ImagesTestHelpers::upload($code, 'Lasagne')['created'] ?? null)[0];
        $photo = ImagesTestHelpers::photo($item);
        $name = $photo['name'];
        ApiTestCase::assertStatusCode(ImagesTestHelpers::putThumb($code, $photo['id'], ImagesTestHelpers::thumb()), 200);

        // The whole file, the thumbnail, one range, several ranges, 416 and 400: all go through ImageResponse.
        foreach ([
            [[], [], 200],
            [['size' => 'thumb'], [], 200],
            [[], ['Range' => 'bytes=0-3'], 206],
            [[], ['Range' => 'bytes=0-3,8-11'], 206],
            [[], ['Range' => 'bytes=999999-'], 416],
            [[], ['Range' => 'items=0-3'], 400],
        ] as [$query, $range, $status]) {
            $response = ApiTestCase::request('GET', "/images/$name", ['query' => $query, 'headers' => ApiTestCase::h($code) + $range]);

            expect($response->status)->toBe($status)
                ->and(ImagesTestHelpers::header($response, 'x-content-type-options'))->toBe('nosniff');
        }
    });
});
