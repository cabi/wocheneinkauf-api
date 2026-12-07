<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;

describe('photos', function () {
    /*
     * Original README "Photos and remembered photos": the app uploads the
     * full JPEG and later a small thumbnail; the server serves both sizes.
     */
    it('turns a photo into an item with a thumbnail and serves both images', function () {
        $code = E2ETestCase::list('photos');
        $before = E2ETestCase::revision(E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]));

        $upload = E2ETestCase::request('POST', '/photos', [
            'query' => ['text' => 'Lasagne', 'author' => 'Ben'],
            'raw' => E2ETestCase::JPEG,
            'headers' => E2ETestCase::h($code) + ['Content-Type' => 'image/jpeg'],
        ]);
        E2ETestCase::assertStatusCode($upload, 200);

        $item = E2ETestCase::created($upload)[0];
        $photo = E2ETestCase::row($item['photo']);
        $photoId = E2ETestCase::intVal($photo['id']);
        $name = E2ETestCase::strVal($photo['name']);

        E2ETestCase::assertStatusCode($upload, 200);
        expect($item['text'])->toBe('Lasagne');
        expect($item['author'])->toBe('Ben');
        expect($photo['thumb'])->toBeFalse();
        expect($name)->toMatch('/^[0-9a-f]{32}\.jpg$/');
        expect($upload->json['skipped'])->toBe(0);
        expect($upload->json['photo_limit_reached'])->toBeFalse();
        expect(E2ETestCase::revision($upload))->toBe($before + 1);

        $full = E2ETestCase::request('GET', "/images/{$name}", ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($full, 200);
        expect($full->headers['content-type'] ?? null)->toBe('image/jpeg');
        expect($full->headers['cache-control'] ?? null)->toBe('no-store');
        expect($full->raw)->toBe(E2ETestCase::JPEG);

        // Without a thumbnail the thumb size serves the full image.
        $fallback = E2ETestCase::request('GET', "/images/{$name}", ['query' => ['size' => 'thumb'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($fallback, 200);
        expect($fallback->raw)->toBe(E2ETestCase::JPEG);

        $thumbBytes = "\xff\xd8\xff\xe0".str_repeat("\x01", 60);
        $thumb = E2ETestCase::request('PUT', "/photos/{$photoId}/thumb", [
            'raw' => $thumbBytes,
            'headers' => E2ETestCase::h($code) + ['Content-Type' => 'image/jpeg'],
        ]);

        E2ETestCase::assertStatusCode($thumb, 200);
        expect($thumb->json)->toBe(['ok' => true, 'revision' => $before + 2]);

        $served = E2ETestCase::request('GET', "/images/{$name}", ['query' => ['size' => 'thumb'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($served, 200);
        expect($served->raw)->toBe($thumbBytes);

        $fullAgain = E2ETestCase::request('GET', "/images/{$name}", ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($fullAgain, 200);

        expect($fullAgain->raw)->toBe(E2ETestCase::JPEG);

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect(E2ETestCase::row(E2ETestCase::items($list)[0]['photo'])['thumb'])->toBeTrue();
        expect($list->json['photos'])->toBe([]);

        // A second thumbnail is refused.
        $second = E2ETestCase::request('PUT', "/photos/{$photoId}/thumb", [
            'raw' => $thumbBytes,
            'headers' => E2ETestCase::h($code) + ['Content-Type' => 'image/jpeg'],
        ]);

        E2ETestCase::assertStatusCode($second, 409);
        E2ETestCase::assertDetail($second, 'thumbnail exists');
    });

    /*
     * Original README "Photos and remembered photos": "Foto merken" keeps a photo
     * in the library, a remembered photo is added again with photo_id, a new
     * caption applies to every item that uses the photo, and forgetting removes
     * the photo from the library only.
     */
    it('remembers a photo, renames it for every item and forgets it again', function () {
        $code = E2ETestCase::list('photos');

        $upload = E2ETestCase::request('POST', '/photos', [
            'query' => ['text' => 'Brot', 'persist' => 'true'],
            'raw' => E2ETestCase::JPEG,
            'headers' => E2ETestCase::h($code) + ['Content-Type' => 'image/jpeg'],
        ]);
        E2ETestCase::assertStatusCode($upload, 200);

        $photoId = E2ETestCase::intVal(E2ETestCase::row(E2ETestCase::created($upload)[0]['photo'])['id']);

        // Re-add the remembered photo as a new item.
        $readded = E2ETestCase::request('POST', '/items', ['json' => ['photo_id' => $photoId, 'text' => 'Brot vom Bäcker'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($readded, 200);
        expect(E2ETestCase::created($readded)[0]['text'])->toBe('Brot vom Bäcker');

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect(array_map(static fn (array $photo): array => [$photo['id'], $photo['label']], E2ETestCase::rows($list->json['photos'])))->toBe([[$photoId, '🍞 Brot']]);

        // Renaming the photo renames every item that uses it.
        $renamed = E2ETestCase::request('PATCH', "/photos/{$photoId}", ['json' => ['label' => '  Käse  '], 'headers' => E2ETestCase::h($code)]);
        E2ETestCase::assertStatusCode($renamed, 200);

        $renamedPhoto = E2ETestCase::row($renamed->json['photo']);

        expect($renamedPhoto['id'])->toBe($photoId);
        expect($renamedPhoto['label'])->toBe('🧀 Käse');

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect(array_map(static fn (array $item): array => [$item['text'], $item['emoji']], E2ETestCase::items($list)))->toBe([
            ['Käse', '🧀'],
            ['Käse', '🧀'],
        ]);
        expect(E2ETestCase::rows($list->json['photos'])[0]['label'])->toBe('🧀 Käse');
        expect(E2ETestCase::revision($renamed))->toBe(E2ETestCase::revision($list));

        // Forgetting removes the photo from the library; the items keep it.
        $forgotten = E2ETestCase::request('DELETE', "/photos/{$photoId}", ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($forgotten, 200);
        expect($forgotten->json['ok'])->toBeTrue();

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect($list->json['photos'])->toBe([]);
        expect(count(E2ETestCase::items($list)))->toBe(2);
        expect(E2ETestCase::items($list)[0]['photo'])->not->toBeNull();
        expect(E2ETestCase::revision($forgotten))->toBe(E2ETestCase::revision($list));

        $again = E2ETestCase::request('DELETE', "/photos/{$photoId}", ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($again, 404);
        E2ETestCase::assertDetail($again, 'photo not found');
    });
});
