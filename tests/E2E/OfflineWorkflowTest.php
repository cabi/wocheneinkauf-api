<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;

/*
 * web/e2e/offline.spec.ts "server wins": a change made on a stale revision is
 * discarded. Original README "API": PATCH and DELETE with ?base= answer 409
 * item_changed when the item changed in the meantime.
 */
describe('offline', function () {
    it('keeps server changes when an offline edit conflicts with them', function () {
        $code = E2ETestCase::list();
        $item = E2ETestCase::addItem('Milch', $code);
        $id = E2ETestCase::intVal($item['id']);

        // Another device renames the item while this device is offline.
        E2ETestCase::assertStatusCode(E2ETestCase::request('PATCH', "/items/{$id}", ['json' => ['text' => 'Hafermilch'], 'headers' => E2ETestCase::h($code)]), 200);
        $before = E2ETestCase::revision(E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]));

        // The offline device still holds the old revision and tries to check the item off.
        $stale = E2ETestCase::request('PATCH', "/items/{$id}", [
            'json' => ['done' => true],
            'query' => ['base' => (string) E2ETestCase::intVal($item['rev'])],
            'headers' => E2ETestCase::h($code),
        ]);

        E2ETestCase::assertStatusCode($stale, 409);
        expect($stale->json)->toBe(['detail' => 'item_changed']);

        $after = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($after, 200);

        expect(E2ETestCase::revision($after))->toBe($before);
        expect(array_map(static fn (array $item): array => [$item['text'], $item['done']], E2ETestCase::items($after)))->toBe([['Hafermilch', false]]);
    });

    /*
     * web/e2e/offline.spec.ts "offline changes stay, are marked and sync
     * later": a new item made offline is accepted once the device is online.
     */
    it('accepts a new item made offline when the device is back online', function () {
        $code = E2ETestCase::list();
        $before = E2ETestCase::revision(E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]));

        $added = E2ETestCase::request('POST', '/items', ['json' => ['text' => 'Käse', 'author' => 'Anna'], 'headers' => E2ETestCase::h($code)]);
        E2ETestCase::assertStatusCode($added, 200);

        $item = E2ETestCase::created($added)[0];

        expect($added->json['skipped'])->toBe(0);
        expect(E2ETestCase::revision($added))->toBe($before + 1);
        expect($item['rev'])->toBe($before + 1);

        // Deleting an item that was removed meanwhile is reported, not silently ignored.
        $removed = E2ETestCase::request('DELETE', '/items/'.E2ETestCase::intVal($item['id']), ['headers' => E2ETestCase::h($code)]);
        $again = E2ETestCase::request('DELETE', '/items/'.E2ETestCase::intVal($item['id']), ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($removed, 200);
        expect($removed->json)->toBe(['ok' => true, 'revision' => $before + 2]);
        E2ETestCase::assertStatusCode($again, 404);
        E2ETestCase::assertDetail($again, 'item not found');
    });

    it('reports a stale delete instead of removing a changed item', function () {
        $code = E2ETestCase::list();
        $item = E2ETestCase::addItem('Brot', $code);
        $id = E2ETestCase::intVal($item['id']);

        // Another device checks the item off while this device is offline.
        E2ETestCase::assertStatusCode(E2ETestCase::request('PATCH', "/items/{$id}", ['json' => ['done' => true], 'headers' => E2ETestCase::h($code)]), 200);

        $stale = E2ETestCase::request('DELETE', "/items/{$id}", ['query' => ['base' => (string) E2ETestCase::intVal($item['rev'])], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($stale, 409);
        E2ETestCase::assertDetail($stale, 'item_changed');

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect(array_map(static fn (array $item): array => [$item['text'], $item['done']], E2ETestCase::items($list)))->toBe([['Brot', true]]);
    });
});
