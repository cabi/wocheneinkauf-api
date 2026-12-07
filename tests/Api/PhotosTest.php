<?php

declare(strict_types=1);

use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;

/**
 * Photo endpoints (POST /photos, PUT /photos/{id}/thumb, PATCH and DELETE
 * /photos/{id}) and the photo features of /items, as the pytest suite of the
 * Python API specifies them. Every test is the port of one pytest function:
     *
 * - test_upload_persist_and_limit:354
 * - test_add_item_with_photo_id:414
 * - test_patch_item_persist:483
 * - test_rename_photo:509
 * - test_forget_photo:532
 * - test_photo_endpoints_isolated:552
 * - test_thumbnail_for_orphaned_photo_is_refused:735
 * - test_thumbnail_move_failure_leaves_no_thumb:746
 * - test_typed_emoji_survives_reuse_and_rename:771
     *
 * The pytest helpers map to PhotosTestHelpers: `upload` is upload(),
 * `get_list` is getList(), `list_id_of` is listId() and `cleanup.run_once`
 * is runCleanup(). Paths that Python builds with `store.image_path()` and
 * `store.thumb_path()` follow plan decision 13 instead:
 * `{WOCHENEINKAUF_IMAGES}/{list_id}/{name}` and `{stem}.thumb.jpg`.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class PhotosTestHelpers
{
    /** THUMB from test_api.py: a JPEG signature followed by 50 filler bytes. */
    public static function thumb(): string
    {
        return "\xff\xd8\xff\xdb".str_repeat("\x01", 50);
    }

    /**
     * `upload()` from test_api.py: POST /photos with the shared JPEG sample.
     *
     * @param array<string, scalar|null> $query further query parameters (author, note, ...)
     * @return array<string, mixed>
     */
    public static function upload(string $code, string $text = '', ?bool $persist = null, array $query = []): array
    {
        if ($persist !== null) {
            $query['persist'] = $persist ? 'true' : 'false';
        }

        return ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => $text] + $query);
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

    /** PUT /photos/{id}/thumb with a raw body. */
    public static function putThumb(string $code, int $photoId, string $bytes): ApiResponse
    {
        return ApiTestCase::request('PUT', "/photos/$photoId/thumb", [
            'raw' => $bytes,
            'headers' => ApiTestCase::h($code),
        ]);
    }

    /**
     * The `created` items of a POST /photos or POST /items body.
     *
     * @param array<string, mixed> $body
     * @return array<int, array<string, mixed>>
     */
    public static function created(array $body): array
    {
        return self::objects($body['created'] ?? null);
    }

    /**
     * The items of GET /list.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function items(string $code): array
    {
        return self::objects(self::getList($code)['items'] ?? null);
    }

    /**
     * The photos of GET /list (the remembered ones).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function photos(string $code): array
    {
        return self::objects(self::getList($code)['photos'] ?? null);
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

    /**
     * The id of an item's photo.
     *
     * @param array<string, mixed> $item
     */
    public static function photoId(array $item): int
    {
        return self::photo($item)['id'];
    }

    /**
     * `[text, emoji]` of an item: the pair the pytest assertions compare.
     *
     * @param array<string, mixed> $item
     * @return array{mixed, mixed}
     */
    public static function textEmoji(array $item): array
    {
        return [$item['text'] ?? null, $item['emoji'] ?? null];
    }

    /**
     * The distinct values of a list (a Python set built from a comprehension),
     * in order of first appearance.
     *
     * @param array<array-key, mixed> $values
     * @return array<int, mixed>
     */
    public static function distinct(array $values): array
    {
        $seen = [];
        foreach ($values as $value) {
            $seen[serialize($value)] = $value;
        }

        return array_values($seen);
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

    /** `store.thumb_path(list_id, name)`: `<stem>.thumb.jpg` next to the image. */
    public static function thumbPath(string $code, string $name): string
    {
        return self::imagePath($code, substr($name, 0, -\strlen('.jpg')).'.thumb.jpg');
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

    /**
     * `cleanup.run_once(ctx.store, ctx.notifier, ctx.settings, now)` from
     * test_api.py, on the seam of plan decision 10:
     * `App\Cleanup\CleanupService::runOnce(now)`. The test passes the id of
     * the service instead of naming the class: the cleanup module does not
     * exist yet, and a missing service is then a failed assertion here.
     */
    public static function runCleanup(string $serviceId, int $now): void
    {
        $cleanup = ApiTestCase::serviceContainer()->get($serviceId);
        if ($cleanup === null || !method_exists($cleanup, 'runOnce')) {
            ApiTestCase::fail("Expected the cleanup service $serviceId with a runOnce() method");
        }

        $cleanup->runOnce($now);
    }
}

describe('test_api.py', function (): void {
    it('test_upload_persist_and_limit — a remembered photo stays in the library, and one photo more than the limit is not remembered', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '1']);
        $code = ApiTestCase::createList();

        $response = ApiTestCase::request('POST', '/photos', [
            'raw' => ApiTestCase::JPEG,
            'query' => ['text' => '  ', 'persist' => 'true'],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 400);
        ApiTestCase::assertDetail($response, 'text required to remember a photo');

        $body = PhotosTestHelpers::upload($code, ' 🍕  Pizza ', true, ['author' => 'Anna']);
        expect($body['photo_limit_reached'] ?? null)->toBeFalse();

        $item = PhotosTestHelpers::created($body)[0];
        expect(PhotosTestHelpers::textEmoji($item))->toBe(['Pizza', '🍕']);

        $photo = PhotosTestHelpers::photo($item);
        ApiTestCase::assertSame(
            [['id' => $photo['id'], 'name' => $photo['name'], 'label' => '🍕 Pizza', 'thumb' => false, 'created_at' => $item['created_at'] ?? null]],
            PhotosTestHelpers::getList($code)['photos'] ?? null,
        );

        // over the limit: created, not remembered, flagged
        $body = PhotosTestHelpers::upload($code, 'Lasagne', true);
        expect($body['photo_limit_reached'] ?? null)->toBeTrue()
            ->and(PhotosTestHelpers::created($body))->toHaveCount(1)
            ->and($body['revision'] ?? null)->toBe(2);
        $data = PhotosTestHelpers::getList($code);
        expect(array_column(PhotosTestHelpers::objects($data['photos'] ?? null), 'label'))->toBe(['🍕 Pizza']);
        expect(array_column(PhotosTestHelpers::items($code), 'text'))->toBe(['Pizza', 'Lasagne']);

        // persist=false is the default behaviour
        $body = PhotosTestHelpers::upload($code, '', false);
        expect($body['photo_limit_reached'] ?? null)->toBeFalse();
    });

    it('test_add_item_with_photo_id — POST /items adds another item for an existing photo of the same list', function (): void {
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        $item = PhotosTestHelpers::created(PhotosTestHelpers::upload($a, 'Brot', true))[0];
        $pid = PhotosTestHelpers::photoId($item);

        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['photo_id' => $pid, 'author' => 'Ben'],
            'headers' => ApiTestCase::h($a),
        ]);
        $body = $response->json;
        ApiTestCase::assertSame(200, $response->status);
        expect($body['skipped'] ?? null)->toBe(0)
            ->and($body['revision'] ?? null)->toBe(2);
        $created = PhotosTestHelpers::created($body);
        expect($created)->toHaveCount(1);
        $again = $created[0];
        expect(PhotosTestHelpers::textEmoji($again))->toBe(['Brot', '🍞'])
            ->and($again['author'] ?? null)->toBe('Ben');
        ApiTestCase::assertSame($item['photo'], $again['photo'] ?? null);

        // exactly one item, no bulk split, duplicates allowed
        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['photo_id' => $pid, 'text' => 'Brot, Käse'],
            'headers' => ApiTestCase::h($a),
        ]);
        expect(array_column(PhotosTestHelpers::created($response->json), 'text'))->toBe(['Brot, Käse']);

        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['photo_id' => $pid, 'text' => str_repeat('x', 201)],
            'headers' => ApiTestCase::h($a),
        ]);
        ApiTestCase::assertStatusCode($response, 400);

        // photo of another list
        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['photo_id' => $pid],
            'headers' => ApiTestCase::h($b),
        ]);
        ApiTestCase::assertStatusCode($response, 404);
        ApiTestCase::assertDetail($response, 'photo not found');

        // without photo_id text is required
        $response = ApiTestCase::request('POST', '/items', ['json' => [], 'headers' => ApiTestCase::h($a)]);
        ApiTestCase::assertStatusCode($response, 400);
    });

    it('test_patch_item_persist — PATCH /items remembers a photo item up to the limit and forgets it again', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '1']);
        $code = ApiTestCase::createList();
        $photo = PhotosTestHelpers::created(PhotosTestHelpers::upload($code))[0];
        $other = PhotosTestHelpers::created(PhotosTestHelpers::upload($code, 'Käse'))[0];
        $photoId = PhotosTestHelpers::photoId($photo);
        $photoItemId = $photo['id'] ?? null;
        ApiTestCase::assertIsInt($photoItemId);
        $otherItemId = $other['id'] ?? null;
        ApiTestCase::assertIsInt($otherItemId);
        $text = PhotosTestHelpers::created(ApiTestCase::addItem('Milch', $code))[0];
        $textItemId = $text['id'] ?? null;
        ApiTestCase::assertIsInt($textItemId);

        $response = ApiTestCase::request('PATCH', "/items/$textItemId", [
            'json' => ['persist' => true],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 400);

        $response = ApiTestCase::request('PATCH', "/items/$photoItemId", [
            'json' => ['persist' => true],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 400);
        ApiTestCase::assertDetail($response, 'text required to remember a photo');

        $response = ApiTestCase::request('PATCH', "/items/$photoItemId", [
            'json' => ['text' => '🍝 Lasagne', 'persist' => true],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertSame(200, $response->status);
        expect(PhotosTestHelpers::textEmoji($response->json))->toBe(['Lasagne', '🍝']);
        $data = PhotosTestHelpers::getList($code);
        expect(array_map(
            static fn (array $photoRow): array => [$photoRow['id'] ?? null, $photoRow['label'] ?? null],
            PhotosTestHelpers::objects($data['photos'] ?? null),
        ))->toBe([[$photoId, '🍝 Lasagne']]);
        $revision = $data['revision'] ?? null;

        $response = ApiTestCase::request('PATCH', "/items/$otherItemId", [
            'json' => ['persist' => true],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertSame(409, $response->status);
        ApiTestCase::assertDetail($response, 'photo_limit');
        expect(PhotosTestHelpers::getList($code)['revision'] ?? null)->toBe($revision);

        $response = ApiTestCase::request('PATCH', "/items/$photoItemId", [
            'json' => ['persist' => false],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 200);
        ApiTestCase::assertSame([], PhotosTestHelpers::getList($code)['photos'] ?? null);

        $response = ApiTestCase::request('PATCH', "/items/$otherItemId", [
            'json' => ['persist' => true],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 200);
    });

    it('test_rename_photo — PATCH /photos/{id} renames a remembered photo and the items that use it', function (): void {
        $code = ApiTestCase::createList();
        $item = PhotosTestHelpers::created(PhotosTestHelpers::upload($code, 'Brot', true))[0];
        $photo = PhotosTestHelpers::photo($item);
        $pid = $photo['id'];
        ApiTestCase::addItem('Brot vom Bäcker', $code, ['photo_id' => $pid]);
        $loose = PhotosTestHelpers::created(PhotosTestHelpers::upload($code))[0];

        foreach (['', '   ', str_repeat('x', 201)] as $label) {
            $response = ApiTestCase::request('PATCH', "/photos/$pid", [
                'json' => ['label' => $label],
                'headers' => ApiTestCase::h($code),
            ]);
            ApiTestCase::assertSame(400, $response->status, 'label of '.\strlen($label).' characters');
        }

        $response = ApiTestCase::request('PATCH', "/photos/$pid", [
            'json' => ['label' => '  Käse  '],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 200);
        $body = $response->json;
        ApiTestCase::assertSame(
            ['id' => $pid, 'name' => $photo['name'], 'label' => '🧀 Käse', 'thumb' => false, 'created_at' => $item['created_at'] ?? null],
            PhotosTestHelpers::object($body['photo'] ?? null),
        );
        $data = PhotosTestHelpers::getList($code);
        expect($body['revision'] ?? null)->toBe($data['revision'] ?? null);
        expect(array_map(PhotosTestHelpers::textEmoji(...), PhotosTestHelpers::objects($data['items'] ?? null)))->toBe([
            ['Käse', '🧀'], ['Käse', '🧀'], ['', null],
        ]);

        $response = ApiTestCase::request('PATCH', '/photos/'.PhotosTestHelpers::photoId($loose), [
            'json' => ['label' => 'x'],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertStatusCode($response, 404);
        ApiTestCase::assertDetail($response, 'photo not found');
    });

    it('test_forget_photo — DELETE /photos/{id} removes a remembered photo, and cleanup deletes its file only when no item uses it', function (): void {
        $now = 1_800_000_000;
        ApiTestCase::mockTime(new DateTimeImmutable('@'.$now));
        $code = ApiTestCase::createList();
        $used = PhotosTestHelpers::created(PhotosTestHelpers::upload($code, 'Brot', true))[0];
        $unused = PhotosTestHelpers::created(PhotosTestHelpers::upload($code, 'Käse', true))[0];
        $unusedItemId = $unused['id'] ?? null;
        ApiTestCase::assertIsInt($unusedItemId);
        $response = ApiTestCase::request('DELETE', "/items/$unusedItemId", ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 200);

        $response = ApiTestCase::request('DELETE', '/photos/'.PhotosTestHelpers::photoId($used), ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertSame(200, $response->status);
        expect($response->json['ok'] ?? null)->toBeTrue();

        $response = ApiTestCase::request('DELETE', '/photos/'.PhotosTestHelpers::photoId($unused), ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 200);
        $data = PhotosTestHelpers::getList($code);
        expect($response->json['revision'] ?? null)->toBe($data['revision'] ?? null);
        ApiTestCase::assertSame([], $data['photos'] ?? null);
        expect(array_column(PhotosTestHelpers::objects($data['items'] ?? null), 'text'))->toBe(['Brot']);

        $response = ApiTestCase::request('DELETE', '/photos/'.PhotosTestHelpers::photoId($used), ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 404);

        // cleanup runs an hour after the photo was orphaned at the frozen time
        ApiTestCase::mockTime(new DateTimeImmutable('@'.($now + 61 * 60)));
        PhotosTestHelpers::runCleanup('App\\Cleanup\\CleanupService', $now + 61 * 60);
        expect(is_file(PhotosTestHelpers::imagePath($code, PhotosTestHelpers::photo($used)['name'])))->toBeTrue(); // still on an item
        expect(file_exists(PhotosTestHelpers::imagePath($code, PhotosTestHelpers::photo($unused)['name'])))->toBeFalse();
    });

    it('test_photo_endpoints_isolated — the photo endpoints of one list answer 404 with the code of another list', function (): void {
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        $item = PhotosTestHelpers::created(PhotosTestHelpers::upload($a, 'Brot', true))[0];
        $photo = PhotosTestHelpers::photo($item);
        $pid = $photo['id'];
        $name = $photo['name'];
        $itemId = $item['id'] ?? null;
        ApiTestCase::assertIsInt($itemId);
        $thumb = PhotosTestHelpers::thumb();

        ApiTestCase::assertSame([], PhotosTestHelpers::getList($b)['photos'] ?? null);

        $requests = [
            ['PUT', "/photos/$pid/thumb", ['raw' => $thumb]],
            ['PATCH', "/photos/$pid", ['json' => ['label' => 'x']]],
            ['DELETE', "/photos/$pid", []],
            ['POST', '/items', ['json' => ['photo_id' => $pid]]],
            ['PATCH', "/items/$itemId", ['json' => ['persist' => false]]],
            ['GET', "/images/$name", ['query' => ['size' => 'thumb']]],
        ];
        foreach ($requests as [$method, $uri, $options]) {
            $response = ApiTestCase::request($method, $uri, ['headers' => ApiTestCase::h($b)] + $options);
            ApiTestCase::assertSame(404, $response->status, "$method $uri");
        }
        expect(PhotosTestHelpers::getList($a)['photos'] ?? null)->toHaveCount(1);
    });

    it('test_thumbnail_for_orphaned_photo_is_refused — PUT /photos/{id}/thumb answers 404 for a photo without items', function (): void {
        $code = ApiTestCase::createList();
        $item = PhotosTestHelpers::created(PhotosTestHelpers::upload($code))[0];
        $photo = PhotosTestHelpers::photo($item);
        $itemId = $item['id'] ?? null;
        ApiTestCase::assertIsInt($itemId);
        $response = ApiTestCase::request('DELETE', "/items/$itemId", ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 200);

        $response = PhotosTestHelpers::putThumb($code, $photo['id'], PhotosTestHelpers::thumb());
        ApiTestCase::assertStatusCode($response, 404);
        ApiTestCase::assertDetail($response, 'photo not found');
        ApiTestCase::assertSame([$photo['name']], PhotosTestHelpers::files($code));
    });

    it('test_thumbnail_move_failure_leaves_no_thumb — a thumbnail whose file cannot be moved into place is not recorded', function (): void {
        $code = ApiTestCase::createList();
        $item = PhotosTestHelpers::created(PhotosTestHelpers::upload($code))[0];
        $photo = PhotosTestHelpers::photo($item);
        $pid = $photo['id'];
        $name = $photo['name'];

        // Failure injection for `monkeypatch.setattr(main.os, "replace", fail)`:
        // a directory occupies the thumbnail's path, so the move onto it fails
        // with EISDIR. Python lets the OSError escape, which is a 500.
        $thumbPath = PhotosTestHelpers::thumbPath($code, $name);
        mkdir($thumbPath, 0777, true);

        $response = PhotosTestHelpers::putThumb($code, $pid, PhotosTestHelpers::thumb());
        ApiTestCase::assertStatusCode($response, 500);
        rmdir($thumbPath); // the monkeypatch.undo() of the pytest test

        expect(PhotosTestHelpers::photo(PhotosTestHelpers::items($code)[0])['thumb'])->toBeFalse();
        // the temp file is removed
        ApiTestCase::assertSame([$name], PhotosTestHelpers::files($code));

        // a retry works (no stale has_thumb -> no 409)
        $response = PhotosTestHelpers::putThumb($code, $pid, PhotosTestHelpers::thumb());
        ApiTestCase::assertStatusCode($response, 200);

        $response = ApiTestCase::request('GET', "/images/$name", [
            'query' => ['size' => 'thumb'],
            'headers' => ApiTestCase::h($code),
        ]);
        ApiTestCase::assertSame(PhotosTestHelpers::thumb(), $response->raw);
    });

    it('test_typed_emoji_survives_reuse_and_rename — a typed emoji becomes the photo label and survives reuse and rename', function (): void {
        $code = ApiTestCase::createList();
        $item = PhotosTestHelpers::created(PhotosTestHelpers::upload($code, '🦄 Käse', true))[0];
        expect(PhotosTestHelpers::textEmoji($item))->toBe(['Käse', '🦄']);
        $pid = PhotosTestHelpers::photoId($item);
        expect(array_column(PhotosTestHelpers::photos($code), 'label'))->toBe(['🦄 Käse']);

        $response = ApiTestCase::request('POST', '/items', ['json' => ['photo_id' => $pid], 'headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertSame(200, $response->status);
        $again = PhotosTestHelpers::created($response->json)[0];
        expect(PhotosTestHelpers::textEmoji($again))->toBe(['Käse', '🦄']);

        // auto emoji: same result as before (label "🍞 Brot" resolves to 🍞 + Brot)
        $brot = PhotosTestHelpers::created(PhotosTestHelpers::upload($code, 'Brot', true))[0];
        $response = ApiTestCase::request('POST', '/items', [
            'json' => ['photo_id' => PhotosTestHelpers::photoId($brot)],
            'headers' => ApiTestCase::h($code),
        ]);
        expect(PhotosTestHelpers::textEmoji(PhotosTestHelpers::created($response->json)[0]))->toBe(['Brot', '🍞']);

        // rename: typed emoji wins, else the automatic one; label = emoji + text
        $rename = function (string $label) use ($code, $pid): ApiResponse {
            return ApiTestCase::request('PATCH', "/photos/$pid", ['json' => ['label' => $label], 'headers' => ApiTestCase::h($code)]);
        };
        $response = $rename('🦄 Gouda');
        expect(PhotosTestHelpers::object($response->json['photo'] ?? null)['label'] ?? null)->toBe('🦄 Gouda');
        $response = $rename('Käse');
        expect(PhotosTestHelpers::object($response->json['photo'] ?? null)['label'] ?? null)->toBe('🧀 Käse');
        $pairs = [];
        foreach (PhotosTestHelpers::items($code) as $candidate) {
            if (PhotosTestHelpers::photo($candidate)['id'] === $pid) {
                $pairs[] = PhotosTestHelpers::textEmoji($candidate);
            }
        }
        ApiTestCase::assertSame([['Käse', '🧀']], PhotosTestHelpers::distinct($pairs));

        // 1-200 on the full label as sent
        $response = $rename('🦄 '.str_repeat('x', 198));
        ApiTestCase::assertSame(200, $response->status); // 200 characters
        $response = $rename('🦄 '.str_repeat('x', 199));
        ApiTestCase::assertSame(400, $response->status);
    });
});
