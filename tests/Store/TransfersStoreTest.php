<?php

declare(strict_types=1);

use App\Store\Store;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;

/*
 * Store level tests of the transfer receipts.
 *
 * tests/test_store.py has no test for transfers, undo or receipts. The only
 * test that talks to the store directly and sends no HTTP request is in
 * tests/test_transfers.py, so this file holds that one test.
 *
 * Mapping from the Python test:
 *
 * - `name, items, _, revision = await store.get_list(1)` becomes
 *   Store::getList(int $listId). The plan does not fix the return shape, so
 *   transfersStoreParts() reads a list in tuple order, an associative array or
 *   an object.
 * - `Store(path, images_dir)` and `await store.init()` have no counterpart:
 *   the PHP app has one migration and no upgrade path (plan decision 6). The
 *   rows of the released schema are inserted with the test connection.
 * - `conn.execute('SELECT COUNT(*) FROM item_transfers')` becomes a query on
 *   ApiTestCase::secondConnection().
 *
 * - test_migration_preserves_lists_from_released_schema: test_transfers.py:189
 */

it('test_migration_preserves_lists_from_released_schema — the store reads a list and its items from the released schema', function (): void {
    $connection = ApiTestCase::secondConnection();
    $connection->executeStatement("INSERT INTO lists (id, key_hash, name, revision, created_at, last_access_at) VALUES (1, 'hash', 'Existing', 3, 1, 1)");
    $connection->executeStatement("INSERT INTO items (list_id, text, text_key, created_at, done, position) VALUES (1, 'Milk', 'milk', 1, 0, 0)");

    $state = transfersStoreParts(transfersStoreOf()->getList(1));

    $items = transfersStoreList($state['items']);
    expect([$state['name'], $state['revision'], transfersStoreField($items[0] ?? null, 'text')])->toBe(['Existing', 3, 'Milk']);
    expect($connection->fetchOne('SELECT COUNT(*) FROM item_transfers'))->toBe(0);
});

function transfersStoreOf(): Store
{
    $container = ApiTestCase::serviceContainer();
    if (!$container->has(Store::class)) {
        Assert::fail(sprintf('The service %s is not registered.', Store::class));
    }

    $store = $container->get(Store::class);
    if (!$store instanceof Store) {
        Assert::fail(sprintf('The service %s is not a %s.', Store::class, Store::class));
    }

    return $store;
}

/**
 * @return array{name: mixed, items: mixed, photos: mixed, revision: mixed}
 */
function transfersStoreParts(mixed $state): array
{
    if (is_object($state)) {
        $state = get_object_vars($state);
    }
    if (!is_array($state)) {
        Assert::fail(sprintf('Store::getList() returned %s, expected name, items, photos and revision.', get_debug_type($state)));
    }
    if (array_is_list($state)) {
        $state = ['name' => $state[0] ?? null, 'items' => $state[1] ?? null, 'photos' => $state[2] ?? null, 'revision' => $state[3] ?? null];
    }

    return ['name' => $state['name'] ?? null, 'items' => $state['items'] ?? null, 'photos' => $state['photos'] ?? null, 'revision' => $state['revision'] ?? null];
}

/**
 * @return array<int|string, mixed>
 */
function transfersStoreList(mixed $value): array
{
    if (!is_array($value)) {
        Assert::fail(sprintf('Expected a list, got %s.', get_debug_type($value)));
    }

    return $value;
}

function transfersStoreField(mixed $value, string $key): mixed
{
    $value = is_object($value) ? get_object_vars($value) : $value;
    if (!is_array($value) || !array_key_exists($key, $value)) {
        Assert::fail(sprintf('Expected an object with the key "%s", got %s.', $key, get_debug_type($value)));
    }

    return $value[$key];
}
