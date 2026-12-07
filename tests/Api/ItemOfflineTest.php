<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;

/*
 * Ports of every test of tests/test_offline.py (wocheneinkauf-api-docker),
 * the file about item revisions and the base precondition of offline clients:
 *
 * - test_rev_set_on_add_and_change (test_offline.py:55)
 * - test_revived_duplicate_gets_new_rev (test_offline.py:66)
 * - test_bulk_add_stamps_every_item (test_offline.py:74)
 * - test_move_keeps_rev (test_offline.py:81)
 * - test_patch_with_matching_base_writes (test_offline.py:90)
 * - test_patch_with_stale_base_conflicts_without_write (test_offline.py:97)
 * - test_patch_base_on_unknown_item_is_404 (test_offline.py:108)
 * - test_delete_with_base (test_offline.py:114)
 * - test_without_base_unchanged (test_offline.py:127)
 *
 * The Python helpers of the file map to: `add()` on ApiTestCase::addItem()
 * with author "A", `items()` on ItemOfflineTestHelpers::byText() and
 * `revision()` on ItemOfflineTestHelpers::revision(). The helpers turn
 * values of a decoded JSON body into typed values and fail as an assertion,
 * never as a PHP error, when a route is missing or answers with another body.
 */

final class ItemOfflineTestHelpers
{
    /**
     * The decoded JSON object of a response body.
     *
     * @return array<string, mixed>
     */
    public static function body(ApiResponse $response): array
    {
        if ($response->json === []) {
            Assert::fail(sprintf('Expected a JSON object body, got HTTP %d: %s', $response->status, $response->raw));
        }

        return $response->json;
    }

    /**
     * POST /items with author "A", as `add()` in test_offline.py does.
     *
     * @return array<string, mixed>
     */
    public static function add(string $text, string $code): array
    {
        return ApiTestCase::addItem($text, $code, ['author' => 'A']);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    public static function firstCreated(array $body): array
    {
        $created = $body['created'] ?? null;
        $first = \is_array($created) ? ($created[0] ?? null) : null;
        if (!\is_array($first)) {
            Assert::fail('Expected at least one created item, got HTTP body '.json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }

        return $first;
    }

    /**
     * The items of GET /list, keyed by text, as `items()` in test_offline.py does.
     *
     * @return array<string, array<array-key, mixed>>
     */
    public static function byText(string $code): array
    {
        $body = self::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));
        $items = $body['items'] ?? null;
        if (!\is_array($items)) {
            Assert::fail('Expected a list of items, got '.get_debug_type($items));
        }

        $byText = [];
        foreach ($items as $item) {
            $text = \is_array($item) ? ($item['text'] ?? null) : null;
            if (!\is_array($item) || !\is_string($text)) {
                Assert::fail('Expected an item object with a text, got '.get_debug_type($item));
            }
            $byText[$text] = $item;
        }

        return $byText;
    }

    public static function intVal(mixed $value): int
    {
        if (!\is_int($value)) {
            Assert::fail('Expected an int, got '.get_debug_type($value));
        }

        return $value;
    }

    /**
     * The revision of GET /list, as `revision()` in test_offline.py does.
     */
    public static function revision(string $code): int
    {
        return self::intVal(self::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]))['revision'] ?? null);
    }

    /**
     * The base revision of an item as a query parameter, as `?base={rev}` does.
     *
     * @param array<array-key, mixed> $item
     *
     * @return array<string, int>
     */
    public static function base(array $item): array
    {
        return ['base' => self::intVal($item['rev'] ?? null)];
    }
}

describe('test_offline.py', function (): void {
    it('test_rev_set_on_add_and_change — an item gets the list revision of each write that touches it', function (): void {
        $code = ApiTestCase::createList();
        $created = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        expect($created['rev'])->toBe(ItemOfflineTestHelpers::revision($code));
        $response = ApiTestCase::request('PATCH', '/items/'.ItemOfflineTestHelpers::intVal($created['id']), ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        $r = ItemOfflineTestHelpers::body($response);
        expect($r['rev'])->toBe(ItemOfflineTestHelpers::revision($code));
        expect($r['rev'])->toBeGreaterThan(ItemOfflineTestHelpers::intVal($created['rev']));
        $response = ApiTestCase::request('PATCH', '/items/'.ItemOfflineTestHelpers::intVal($created['id']), ['json' => ['note' => '1 l'], 'headers' => ApiTestCase::h($code)]);
        $r2 = ItemOfflineTestHelpers::body($response);
        expect($r2['rev'])->toBeGreaterThan(ItemOfflineTestHelpers::intVal($r['rev']));
        expect(ItemOfflineTestHelpers::byText($code)['Milch']['rev'])->toBe($r2['rev']);
    });

    it('test_revived_duplicate_gets_new_rev — re-adding a done item gives it the new revision', function (): void {
        $code = ApiTestCase::createList();
        $item = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        $itemId = ItemOfflineTestHelpers::intVal($item['id']);
        $done = ItemOfflineTestHelpers::body(ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]));
        $revived = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('milch', $code));
        expect($revived['id'])->toBe($item['id'])
            ->and($revived['rev'])->toBeGreaterThan(ItemOfflineTestHelpers::intVal($done['rev']));
    });

    it('test_bulk_add_stamps_every_item — every item of a bulk add gets the same new revision', function (): void {
        $code = ApiTestCase::createList();
        $created = ItemOfflineTestHelpers::add('Milch, Brot', $code)['created'] ?? null;
        if (!\is_array($created)) {
            Assert::fail('Expected a list of created items, got '.get_debug_type($created));
        }
        $rev = ItemOfflineTestHelpers::revision($code);
        expect(array_column($created, 'rev'))->toBe([$rev, $rev]);
    });

    it('test_move_keeps_rev — moving an item changes the order but not the item revision', function (): void {
        $code = ApiTestCase::createList();
        $a = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        $b = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Brot', $code));
        ApiTestCase::request('POST', '/items/'.ItemOfflineTestHelpers::intVal($b['id']).'/move', ['json' => ['after' => null], 'headers' => ApiTestCase::h($code)]);
        $now = ItemOfflineTestHelpers::byText($code);
        expect($now['Milch']['rev'])->toBe($a['rev'])
            ->and($now['Brot']['rev'])->toBe($b['rev']);
    });

    it('test_patch_with_matching_base_writes — PATCH /items/{id}?base=<current rev> writes', function (): void {
        $code = ApiTestCase::createList();
        $a = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        $response = ApiTestCase::request('PATCH', '/items/'.ItemOfflineTestHelpers::intVal($a['id']), ['query' => ItemOfflineTestHelpers::base($a), 'json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(200)
            ->and(ItemOfflineTestHelpers::body($response)['done'])->toBeTrue();
    });

    it('test_patch_with_stale_base_conflicts_without_write — PATCH with an old base answers 409 item_changed and writes nothing', function (): void {
        $code = ApiTestCase::createList();
        $a = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        $itemId = ItemOfflineTestHelpers::intVal($a['id']);
        ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['text' => 'Hafermilch'], 'headers' => ApiTestCase::h($code)]);
        $before = ItemOfflineTestHelpers::revision($code);
        $response = ApiTestCase::request('PATCH', "/items/$itemId", ['query' => ItemOfflineTestHelpers::base($a), 'json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(409)
            ->and($response->json)->toBe(['detail' => 'item_changed']);
        expect(ItemOfflineTestHelpers::revision($code))->toBe($before);
        expect(ItemOfflineTestHelpers::byText($code)['Hafermilch']['done'])->toBeFalse();
    });

    it('test_patch_base_on_unknown_item_is_404 — PATCH with a base on an unknown item answers 404 item not found', function (): void {
        $code = ApiTestCase::createList();
        $response = ApiTestCase::request('PATCH', '/items/999', ['query' => ['base' => 1], 'json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(404)
            ->and($response->json)->toBe(['detail' => 'item not found']);
    });

    it('test_delete_with_base — DELETE /items/{id}?base= conflicts on a stale base and deletes with the current one', function (): void {
        $code = ApiTestCase::createList();
        $a = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        $itemId = ItemOfflineTestHelpers::intVal($a['id']);
        ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        $response = ApiTestCase::request('DELETE', "/items/$itemId", ['query' => ItemOfflineTestHelpers::base($a), 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(409)
            ->and($response->json)->toBe(['detail' => 'item_changed']);
        $fresh = ItemOfflineTestHelpers::byText($code)['Milch'];
        $response = ApiTestCase::request('DELETE', "/items/$itemId", ['query' => ItemOfflineTestHelpers::base($fresh), 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(200);
        $response = ApiTestCase::request('DELETE', "/items/$itemId", ['query' => ItemOfflineTestHelpers::base($fresh), 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(404)
            ->and($response->json)->toBe(['detail' => 'item not found']);
    });

    it('test_without_base_unchanged — PATCH and DELETE without a base keep working', function (): void {
        $code = ApiTestCase::createList();
        $a = ItemOfflineTestHelpers::firstCreated(ItemOfflineTestHelpers::add('Milch', $code));
        $itemId = ItemOfflineTestHelpers::intVal($a['id']);
        ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['text' => 'Hafermilch'], 'headers' => ApiTestCase::h($code)]);
        $response = ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(200);
        $response = ApiTestCase::request('DELETE', "/items/$itemId", ['headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(200);
    });
});
