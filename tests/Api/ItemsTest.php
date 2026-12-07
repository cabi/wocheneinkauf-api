<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;

/*
 * Ports of the item routes of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_add_bulk_duplicates_and_limits (test_api.py:192)
 * - test_item_links (test_api.py:216)
 * - test_patch_delete_clear (test_api.py:252)
 * - test_move_items_shared_order (test_api.py:798)
 *
 * ItemsTestHelpers turns values of a decoded JSON body into typed values.
 * Every helper fails as an assertion when a route is missing or answers with
 * another body, so the tests stay red for the missing routes and never end
 * as PHP errors.
 */

final class ItemsTestHelpers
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

    public static function intVal(mixed $value): int
    {
        if (!\is_int($value)) {
            Assert::fail('Expected an int, got '.get_debug_type($value));
        }

        return $value;
    }


    /**
     * @return array<array-key, mixed>
     */
    public static function item(mixed $item): array
    {
        if (!\is_array($item)) {
            Assert::fail('Expected an item object, got '.get_debug_type($item));
        }

        return $item;
    }

    /**
     * @return array<int, array<array-key, mixed>>
     */
    public static function items(mixed $items): array
    {
        if (!\is_array($items)) {
            Assert::fail('Expected a list of items, got '.get_debug_type($items));
        }

        return array_map(self::item(...), array_values($items));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<int, array<array-key, mixed>>
     */
    public static function created(array $body): array
    {
        return self::items($body['created'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    public static function firstCreated(array $body): array
    {
        $created = self::created($body);
        if (!isset($created[0])) {
            Assert::fail('Expected at least one created item');
        }

        return $created[0];
    }

    /**
     * The given keys of every item, in the given order (a Python list of tuples).
     *
     * @param array<int, array<array-key, mixed>> $items
     * @param array<int, string>               $keys
     *
     * @return array<int, array<int, mixed>>
     */
    public static function project(array $items, array $keys): array
    {
        return array_map(
            static function (array $item) use ($keys): array {
                    return array_map(static function (string $key) use ($item): mixed {
                        Assert::assertArrayHasKey($key, $item, 'The item has no "'.$key.'" key');

                        return $item[$key];
                    }, $keys);
                },
            $items,
        );
    }

    /**
     * @param array<int, array<array-key, mixed>> $items
     *
     * @return array<int, int>
     */
    public static function ids(array $items): array
    {
        return array_map(self::intVal(...), array_column($items, 'id'));
    }
}

describe('test_api.py', function (): void {
    it('test_add_bulk_duplicates_and_limits — POST /items splits bulk text, skips duplicates and limits text and author', function (): void {
        $code = ApiTestCase::createList();
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => "Tomaten, Käse;\nMilch", 'author' => '  Anna  '], 'headers' => ApiTestCase::h($code)]);
        $body = ItemsTestHelpers::body($response);
        expect(ItemsTestHelpers::project(ItemsTestHelpers::created($body), ['text', 'emoji', 'author']))->toBe([
            ['Tomaten', '🍅', 'Anna'], ['Käse', '🧀', 'Anna'], ['Milch', '🥛', 'Anna'],
        ]);
        expect($body['skipped'])->toBe(0)
            ->and($body['revision'])->toBe(1);

        $body = ItemsTestHelpers::body(ApiTestCase::request('POST', '/items', ['json' => ['text' => 'KÄSE, 🍕 Pizza'], 'headers' => ApiTestCase::h($code)]));
        expect($body['skipped'])->toBe(1);
        expect(ItemsTestHelpers::project(ItemsTestHelpers::created($body), ['text', 'emoji', 'author']))->toBe([['Pizza', '🍕', null]]);

        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => ' , ;'], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => str_repeat('x', 201)], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);

        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Brot', 'author' => str_repeat('a', 50)], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::firstCreated(ItemsTestHelpers::body($response))['author'])->toBe(str_repeat('a', 40));

        $items = ItemsTestHelpers::items(ItemsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]))['items'] ?? null);
        expect(array_column($items, 'text'))->toBe(['Tomaten', 'Käse', 'Milch', 'Pizza', 'Brot']);
        // A Python set: the keys, whatever their order.
        expect(array_keys($items[0]))->toEqualCanonicalizing(['id', 'text', 'emoji', 'created_at', 'author', 'done', 'photo', 'link', 'note', 'rev']);
        expect($items[0]['photo'])->toBeNull()
            ->and($items[0]['link'])->toBeNull();
    });

    it('test_item_links — the first http(s) URL of the text is the item link', function (): void {
        $code = ApiTestCase::createList();
        $text = 'Tomaten https://shop.de/tomaten?x=1,2 und https://b.de/milch';
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => "$text, Käse"], 'headers' => ApiTestCase::h($code)]);
        $created = ItemsTestHelpers::created(ItemsTestHelpers::body($response));
        expect(ItemsTestHelpers::project($created, ['text', 'emoji', 'link']))->toBe([
            [$text, '🍅', 'https://shop.de/tomaten?x=1,2'], ['Käse', '🧀', null],
        ]);

        // Words inside a URL pick no emoji; a link-only item gets none either.
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Brot https://x.de/kaese'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::firstCreated(ItemsTestHelpers::body($response))['emoji'])->toBe('🍞');
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'https://x.de/milch'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::firstCreated(ItemsTestHelpers::body($response))['emoji'])->toBeNull();

        // The duplicate check ignores links.
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'TOMATEN UND'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::body($response)['skipped'])->toBe(1);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Käse https://k.de'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::body($response)['skipped'])->toBe(1);

        // Links do not count against the 200 characters, the whole text has 4000.
        $longLink = 'https://a.de/'.str_repeat('x', 1500);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => str_repeat('y', 200).' '.$longLink], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::firstCreated(ItemsTestHelpers::body($response))['link'])->toBe($longLink);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => str_repeat('z', 201).' https://a.de'], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'w https://a.de/'.str_repeat('x', 4000)], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);

        // Editing replaces the link with the first one in the new text.
        $item = $created[0];
        $itemId = ItemsTestHelpers::intVal($item['id']);
        $response = ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['text' => 'Tomaten'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::body($response)['link'])->toBeNull();
        $response = ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['text' => 'Tomaten https://c.de'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::body($response)['link'])->toBe('https://c.de');
        $items = ItemsTestHelpers::items(ItemsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]))['items'] ?? null);
        expect($items[0]['link'])->toBe('https://c.de');
    });

    it('test_patch_delete_clear — PATCH, DELETE /items/{id} and clearing done items keep the revision', function (): void {
        $code = ApiTestCase::createList();
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Tomaten, Milch'], 'headers' => ApiTestCase::h($code)]);
        $created = ItemsTestHelpers::created(ItemsTestHelpers::body($response));
        $tomId = ItemsTestHelpers::intVal($created[0]['id']);
        $milkId = ItemsTestHelpers::intVal($created[1]['id']);

        $response = ApiTestCase::request('PATCH', "/items/$tomId", ['json' => ['text' => 'Gurken'], 'headers' => ApiTestCase::h($code)]);
        $body = ItemsTestHelpers::body($response);
        expect($body['text'])->toBe('Gurken')
            ->and($body['emoji'])->toBe('🥒');
        $response = ApiTestCase::request('PATCH', "/items/$tomId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::body($response)['done'])->toBeTrue();

        $response = ApiTestCase::request('PATCH', "/items/$milkId", ['json' => ['text' => 'GURKEN'], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(409);
        $response = ApiTestCase::request('PATCH', "/items/$milkId", ['json' => [], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        $response = ApiTestCase::request('PATCH', "/items/$milkId", ['json' => ['text' => '  '], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        $response = ApiTestCase::request('PATCH', '/items/99999', ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(404)
            ->and($response->json)->toBe(['detail' => 'item not found']);

        $response = ApiTestCase::request('DELETE', '/items', ['headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        $response = ApiTestCase::request('DELETE', '/items', ['query' => ['done' => 'true'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemsTestHelpers::body($response)['removed'])->toBe(1);

        $response = ApiTestCase::request('DELETE', "/items/$milkId", ['headers' => ApiTestCase::h($code)]);
        $deleted = ItemsTestHelpers::body($response);
        expect($deleted['ok'])->toBeTrue();
        $response = ApiTestCase::request('DELETE', "/items/$milkId", ['headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(404);

        $body = ItemsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));
        expect($body['items'])->toBe([])
            ->and($body['revision'])->toBe($deleted['revision']);
    });

    it('test_move_items_shared_order — POST /items/{id}/move renumbers the shared order of text and photo items', function (): void {
        $code = ApiTestCase::createList();
        $texts = function () use ($code): array {
            $body = ItemsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));

            return array_column(ItemsTestHelpers::items($body['items'] ?? null), 'text');
        };

        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'A, B, C, D'], 'headers' => ApiTestCase::h($code)]);
        [$a, $b, , $d] = ItemsTestHelpers::ids(ItemsTestHelpers::created(ItemsTestHelpers::body($response)));
        expect($texts())->toBe(['A', 'B', 'C', 'D']);

        $before = ItemsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]))['revision'];
        $response = ApiTestCase::request('POST', "/items/$d/move", ['json' => ['after' => null], 'headers' => ApiTestCase::h($code)]);
        expect($response->json)->toBe(['ok' => true, 'revision' => ItemsTestHelpers::intVal($before) + 1]);
        expect($texts())->toBe(['D', 'A', 'B', 'C']);
        ApiTestCase::request('POST', "/items/$d/move", ['json' => ['after' => $b], 'headers' => ApiTestCase::h($code)]);
        expect($texts())->toBe(['A', 'B', 'D', 'C']);

        // New items go to the end; a checked-off item that is added again keeps its place.
        ApiTestCase::request('PATCH', "/items/$a", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        ApiTestCase::request('POST', '/items', ['json' => ['text' => 'E, a'], 'headers' => ApiTestCase::h($code)]);
        expect($texts())->toBe(['A', 'B', 'D', 'C', 'E']);

        $response = ApiTestCase::request('POST', "/items/$a/move", ['json' => ['after' => $a], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        $response = ApiTestCase::request('POST', "/items/$a/move", ['json' => ['after' => 999999], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(404);
        $response = ApiTestCase::request('POST', '/items/999999/move', ['json' => ['after' => null], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(404);
        $other = ApiTestCase::createList();
        $response = ApiTestCase::request('POST', "/items/$a/move", ['json' => ['after' => null], 'headers' => ApiTestCase::h($other)]);
        expect($response->status)->toBe(404);
    });
});
