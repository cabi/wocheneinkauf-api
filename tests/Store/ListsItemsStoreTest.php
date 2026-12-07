<?php

declare(strict_types=1);

use App\Exception\Conflict;
use App\Exception\EmptyText;
use App\Exception\ItemNotFound;
use App\Exception\ListNotFound;
use App\Store\ListRow;
use App\Store\Store;
use App\Tests\ApiTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Assert;

/*
 * Ports of the list and item rows of tests/test_store.py
 * (wocheneinkauf-api-docker):
 *
 * - test_create_and_find_list (test_store.py:58)
 * - test_duplicate_key_hash_conflict (test_store.py:66)
 * - test_rename_bumps_revision (test_store.py:72)
 * - test_unknown_list (test_store.py:79)
 * - test_touch_throttled (test_store.py:95)
 * - test_add_items_created_and_skipped (test_store.py:110)
 * - test_add_items_empty_raises (test_store.py:130)
 * - test_same_text_allowed_in_two_lists (test_store.py:136)
 * - test_revive_done_item (test_store.py:144)
 * - test_revive_only_within_list (test_store.py:161)
 * - test_update_item (test_store.py:171)
 * - test_update_item_errors (test_store.py:184)
 * - test_delete_item_and_done (test_store.py:201)
 * - test_duplicates_casefold_beyond_ascii (test_store.py:592)
 * - test_concurrent_adds_same_text_one_wins (test_store.py:612)
 * - test_ids_never_reused (test_store.py:625)
 *
 * Not ported: test_init_is_idempotent (test_store.py:44). It calls
 * `Store.init()` twice and reads the `schema_version` table. The PHP store has
 * no `init()`: Doctrine migrations create the schema, and the test schema
 * (tests/Support/schema.sql) has no `schema_version` table.
 *
 * Python `app.store.Store` -> PHP `App\Store\Store`, called with the Python
 * method names in camelCase and the same parameters in the same order:
 *
 * - create_list(key_hash, name, now) -> createList(): int (the list id)
 * - find_list(key_hash) -> findList(): ?ListRow
 * - get_list(list_id) -> getList(): [name, items, photos, revision]
 * - rename(list_id, name) -> rename(): int (the new revision)
 * - revision(list_id) -> revision(): ?int
 * - touch(list_id, now) -> touch()
 * - add_items(list_id, resolved, author, now) -> addItems(): [created, skipped, revision]
 * - add_photo(list_id, caption, emoji, author, name, now) -> addPhoto()
 * - add_photo_item(list_id, photo_id, text_emoji, author, now, resolve) -> addPhotoItem()
 * - update_item(list_id, item_id, text_emoji, done) -> updateItem(): the item
 * - delete_item(list_id, item_id, now) -> deleteItem(): int (the new revision)
 * - delete_done(list_id, now) -> deleteDone(): [removed, revision]
 * - delete_expired(now, empty_days, idle_days) -> deleteExpired(): list ids
 *
 * Conventions of the port: a Python tuple is a positional PHP array, so
 * `("Milch", None)` is `['Milch', null]` and `get_list()` returns
 * `[name, items, photos, revision]`. Items are the arrays of the Python item
 * JSON (keys text, emoji, author, done, photo, id, created_at, ...).
 * `ListRow(id, name, revision, created_at, last_access_at)` is the class
 * `App\Store\ListRow` with public properties `id`, `name`, `revision`,
 * `createdAt`, `lastAccessAt`. `resolve` is any callable with the contract of
 * `app.emojis.resolve`: `(label) -> [text, emoji]`.
 *
 * Python store exceptions -> PHP exceptions: `NotFound("list")` ->
 * `App\Exception\ListNotFound`, `NotFound("item")` -> `ItemNotFound`,
 * `Conflict` -> `App\Exception\Conflict`, `EmptyText` ->
 * `App\Exception\EmptyText`, and the built-in `ValueError` of
 * `update_item()` ("nothing to change") -> `\ValueError`.
 */

final class ListsItemsStoreTestHelpers
{
    public const NOW = 1_800_000_000;

    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    /** The App\Store\Store service of the test container. */
    public static function store(): Store
    {
        $store = ApiTestCase::serviceContainer()->get(Store::class);
        if (!$store instanceof Store) {
            Assert::fail('Expected the service '.Store::class.' in the test container');
        }

        return $store;
    }

    /**
     * `new_list()` of test_store.py: a list and the hash of its code.
     *
     * @return array{int, string}
     */
    public static function newList(Store $store, string $name = 'Test', int $now = self::NOW): array
    {
        $code = '';
        for ($i = 0; $i < 26; ++$i) {
            $code .= self::ALPHABET[random_int(0, 31)];
        }
        $key = hash('sha256', $code);

        return [$store->createList($key, $name, $now), $key];
    }

    /**
     * `texts()` of test_store.py: [text, done] of every item of the list.
     *
     * @return array<int, array{mixed, mixed}>
     */
    public static function texts(Store $store, int $listId): array
    {
        return array_map(
            static fn (array $item): array => [$item['text'], $item['done']],
            self::items($store->getList($listId)[1] ?? null),
        );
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
     * @return array<array-key, mixed>
     */
    public static function item(mixed $item): array
    {
        if (!\is_array($item)) {
            Assert::fail('Expected an item array, got '.get_debug_type($item));
        }

        return $item;
    }

    public static function itemId(mixed $item): int
    {
        $id = \is_array($item) ? ($item['id'] ?? null) : null;
        if (!\is_int($id)) {
            Assert::fail('Expected an item id, got '.get_debug_type($id));
        }

        return $id;
    }

    /** findList() of the store, or a failed assertion when the row is missing. */
    public static function findList(Store $store, string $key): ListRow
    {
        $row = $store->findList($key);
        if ($row === null) {
            Assert::fail("Expected a list row for key $key");
        }

        return $row;
    }
}

describe('test_store.py', function (): void {
    it('test_create_and_find_list — createList() stores the row and findList() returns it by key hash', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$lid, $key] = ListsItemsStoreTestHelpers::newList($store, 'Familie');
        $row = ListsItemsStoreTestHelpers::findList($store, $key);
        expect($row->id)->toBe($lid)
            ->and($row->name)->toBe('Familie')
            ->and($row->revision)->toBe(0)
            ->and($row->createdAt)->toBe(ListsItemsStoreTestHelpers::NOW)
            ->and($row->lastAccessAt)->toBe(ListsItemsStoreTestHelpers::NOW);
        expect($store->findList(str_repeat('0', 64)))->toBeNull();
        expect($store->getList($lid))->toBe(['Familie', [], [], 0]);
    });

    it('test_duplicate_key_hash_conflict — createList() with a known key hash raises Conflict', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [, $key] = ListsItemsStoreTestHelpers::newList($store);
        expect(fn () => $store->createList($key, 'Other', ListsItemsStoreTestHelpers::NOW))->toThrow(Conflict::class);
    });

    it('test_rename_bumps_revision — rename() returns the new revision', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$lid, $key] = ListsItemsStoreTestHelpers::newList($store);
        expect($store->rename($lid, 'Neu'))->toBe(1);
        expect($store->getList($lid))->toBe(['Neu', [], [], 1]);
        expect(ListsItemsStoreTestHelpers::findList($store, $key)->name)->toBe('Neu');
    });

    it('test_unknown_list — list operations on an unknown list raise ListNotFound', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        $resolve = static fn (string $label): array => [$label, null];
        expect(fn () => $store->getList(999))->toThrow(ListNotFound::class);
        expect(fn () => $store->rename(999, 'x'))->toThrow(ListNotFound::class);
        expect(fn () => $store->addItems(999, [['Milch', null]], null, $now))->toThrow(ListNotFound::class);
        expect(fn () => $store->addPhoto(999, '', null, null, str_repeat('a', 32).'.jpg', $now))->toThrow(ListNotFound::class);
        expect(fn () => $store->addPhotoItem(999, 1, null, null, $now, $resolve))->toThrow(ListNotFound::class);
        expect(fn () => $store->deleteDone(999, $now))->toThrow(ListNotFound::class);
        expect($store->revision(999))->toBeNull();
    });

    it('test_touch_throttled — touch() stores an access time only when it is over an hour newer', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$lid, $key] = ListsItemsStoreTestHelpers::newList($store);
        $now = ListsItemsStoreTestHelpers::NOW;
        $store->touch($lid, $now + 3600); // exactly 1 h: not older than 1 h
        expect(ListsItemsStoreTestHelpers::findList($store, $key)->lastAccessAt)->toBe($now);
        $store->touch($lid, $now + 3601);
        expect(ListsItemsStoreTestHelpers::findList($store, $key)->lastAccessAt)->toBe($now + 3601);
        $store->touch($lid, $now + 3601 + 1800);
        expect(ListsItemsStoreTestHelpers::findList($store, $key)->lastAccessAt)->toBe($now + 3601);
        // touching does not change the revision
        expect($store->revision($lid))->toBe(0);
    });

    it('test_add_items_created_and_skipped — addItems() skips a duplicate text and bumps the revision once', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        [$created, $skipped, $rev] = $store->addItems($lid, [['Tomaten', '🍅'], ['Käse', '🧀'], ['tomaten', '🍅']], 'Anna', $now);
        expect($skipped)->toBe(1);
        expect($rev)->toBe(1);
        $created = ListsItemsStoreTestHelpers::items($created);
        expect(array_map(
            static fn (array $c): array => [$c['text'], $c['emoji'], $c['author'], $c['done'], $c['photo']],
            $created,
        ))->toBe([
            ['Tomaten', '🍅', 'Anna', false, null], ['Käse', '🧀', 'Anna', false, null],
        ]);
        foreach ($created as $c) {
            expect($c['id'])->toBeInt()
                ->and($c['created_at'])->toBe($now);
        }
        // all duplicates: no revision bump
        expect($store->addItems($lid, [['TOMATEN', null]], null, $now))->toBe([[], 1, 1]);
        [, $items, , $rev] = $store->getList($lid);
        expect(array_column(ListsItemsStoreTestHelpers::items($items), 'text'))->toBe(['Tomaten', 'Käse']);
        expect($rev)->toBe(1);
    });

    it('test_add_items_empty_raises — addItems() without parts raises EmptyText', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        expect(fn () => $store->addItems($lid, [], null, ListsItemsStoreTestHelpers::NOW))->toThrow(EmptyText::class);
    });

    it('test_same_text_allowed_in_two_lists — the same text is allowed in two lists', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$a] = ListsItemsStoreTestHelpers::newList($store);
        [$b] = ListsItemsStoreTestHelpers::newList($store);
        [$createdA] = $store->addItems($a, [['Milch', '🥛']], null, ListsItemsStoreTestHelpers::NOW);
        [$createdB, $skippedB] = $store->addItems($b, [['Milch', '🥛']], null, ListsItemsStoreTestHelpers::NOW);
        expect(ListsItemsStoreTestHelpers::items($createdA))->toHaveCount(1);
        expect(ListsItemsStoreTestHelpers::items($createdB))->toHaveCount(1);
        expect($skippedB)->toBe(0);
    });

    it('test_revive_done_item — adding the text of a done item revives that item', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        [$created] = $store->addItems($lid, [['Milch', null]], 'Anna', $now);
        $item = ListsItemsStoreTestHelpers::items($created)[0];
        $store->updateItem($lid, ListsItemsStoreTestHelpers::itemId($item), null, true);
        [$created, $skipped, $rev] = $store->addItems($lid, [['milch', '🥛']], 'Ben', $now + 5);
        expect($skipped)->toBe(0);
        $created = ListsItemsStoreTestHelpers::items($created);
        expect($created)->toHaveCount(1);
        $revived = $created[0];
        expect($revived['id'])->toBe($item['id'])
            ->and($revived['done'])->toBeFalse()
            ->and($revived['author'])->toBe('Ben')
            ->and($revived['emoji'])->toBe('🥛')
            ->and($revived['created_at'])->toBe($now + 5)
            ->and($revived['text'])->toBe('Milch')
            ->and($rev)->toBe(3);
    });

    it('test_revive_only_within_list — a done item is revived only in its own list', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$a] = ListsItemsStoreTestHelpers::newList($store);
        [$b] = ListsItemsStoreTestHelpers::newList($store);
        [$created] = $store->addItems($a, [['Milch', null]], null, ListsItemsStoreTestHelpers::NOW);
        $item = ListsItemsStoreTestHelpers::items($created)[0];
        $store->updateItem($a, ListsItemsStoreTestHelpers::itemId($item), null, true);
        [$created] = $store->addItems($b, [['Milch', null]], null, ListsItemsStoreTestHelpers::NOW);
        expect(ListsItemsStoreTestHelpers::itemId(ListsItemsStoreTestHelpers::items($created)[0]))->not->toBe($item['id']);
        expect(ListsItemsStoreTestHelpers::texts($store, $a))->toBe([['Milch', true]]);
    });

    it('test_update_item — updateItem() changes text, emoji and done and returns the item', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        [$created] = $store->addItems($lid, [['Milch', null]], 'Anna', ListsItemsStoreTestHelpers::NOW);
        $itemId = ListsItemsStoreTestHelpers::itemId(ListsItemsStoreTestHelpers::items($created)[0]);

        $updated = ListsItemsStoreTestHelpers::item($store->updateItem($lid, $itemId, ['Hafermilch', '🥛'], null));
        expect($updated['text'])->toBe('Hafermilch')
            ->and($updated['emoji'])->toBe('🥛')
            ->and($updated['author'])->toBe('Anna');
        $updated = ListsItemsStoreTestHelpers::item($store->updateItem($lid, $itemId, null, true));
        expect($updated['done'])->toBeTrue()
            ->and($updated['text'])->toBe('Hafermilch');
        $updated = ListsItemsStoreTestHelpers::item($store->updateItem($lid, $itemId, ['Milch', null], false));
        expect([$updated['text'], $updated['done']])->toBe(['Milch', false]);
        expect($store->revision($lid))->toBe(4);
    });

    it('test_update_item_errors — updateItem() raises on a duplicate, empty text, unknown item and nothing to change', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        [$created] = $store->addItems($lid, [['Milch', null], ['Käse', null]], null, ListsItemsStoreTestHelpers::NOW);
        $created = ListsItemsStoreTestHelpers::items($created);
        $milchId = ListsItemsStoreTestHelpers::itemId($created[0]);
        $kaeseId = ListsItemsStoreTestHelpers::itemId($created[1]);

        expect(fn () => $store->updateItem($lid, $kaeseId, ['MILCH', null], null))->toThrow(Conflict::class);
        expect(fn () => $store->updateItem($lid, $kaeseId, ['', null], null))->toThrow(EmptyText::class);
        expect(fn () => $store->updateItem($lid, 12345, null, true))->toThrow(ItemNotFound::class);
        expect(fn () => $store->updateItem($lid, $milchId, null, null))->toThrow(ValueError::class);
        // failed updates change nothing
        expect($store->revision($lid))->toBe(1);
        expect(ListsItemsStoreTestHelpers::texts($store, $lid))->toBe([['Milch', false], ['Käse', false]]);
    });

    it('test_delete_item_and_done — deleteItem() and deleteDone() return the new revision', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        [$created] = $store->addItems($lid, [['A', null], ['B', null], ['C', null]], null, $now);
        $created = ListsItemsStoreTestHelpers::items($created);
        $aId = ListsItemsStoreTestHelpers::itemId($created[0]);
        expect($store->deleteItem($lid, $aId, $now))->toBe(2);
        expect(fn () => $store->deleteItem($lid, $aId, $now))->toThrow(ItemNotFound::class);
        // nothing done: no bump
        expect($store->deleteDone($lid, $now))->toBe([0, 2]);
        $store->updateItem($lid, ListsItemsStoreTestHelpers::itemId($created[1]), null, true);
        expect($store->deleteDone($lid, $now))->toBe([1, 4]);
        expect(ListsItemsStoreTestHelpers::texts($store, $lid))->toBe([['C', false]]);
    });

    it('test_duplicates_casefold_beyond_ascii — the duplicate key folds case beyond ASCII and photo captions are not unique', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        [$created, $skipped] = $store->addItems($lid, [['Käse', null], ['KÄSE', null], ['käse', null], ['Äpfel', null]], null, $now);
        $created = ListsItemsStoreTestHelpers::items($created);
        expect(array_column($created, 'text'))->toBe(['Käse', 'Äpfel']);
        expect($skipped)->toBe(2);
        // revive a done item across umlaut case
        $apfelId = ListsItemsStoreTestHelpers::itemId($created[1]);
        $store->updateItem($lid, $apfelId, null, true);
        [$revived, $skipped] = $store->addItems($lid, [['ÄPFEL', null]], null, $now);
        expect($skipped)->toBe(0);
        expect(ListsItemsStoreTestHelpers::itemId(ListsItemsStoreTestHelpers::items($revived)[0]))->toBe($apfelId);
        // rename onto an existing text in other case = conflict
        expect(fn () => $store->updateItem($lid, $apfelId, ['KÄSE', null], null))->toThrow(Conflict::class);
        // photo captions are not unique
        $store->addPhoto($lid, 'Käse', null, null, str_repeat('a', 32).'.jpg', $now);
        $store->addPhoto($lid, 'KÄSE', null, null, str_repeat('b', 32).'.jpg', $now);
    });

    it('test_concurrent_adds_same_text_one_wins — writers adding the same text create one item and the rest skip', function (): void {
        /*
         * One PHP process cannot run the eight coroutines of the Python test,
         * so the port interleaves two connections deterministically and
         * without sleeps. Its list is the first one.
         *
         * 1. Writer two (ApiTestCase::secondConnection()) opens a transaction
         *    and looks for the text with a plain read. It holds no lock and
         *    sees no item.
         * 2. Writer one is the store. It takes the list lock (decision 6),
         *    inserts the item and commits. Nothing of writer two can block it.
         * 3. The insert of writer two, decided from the read of step 1, hits
         *    the unique index items_text_unique, the backstop of decision 6.
         *    Writer two rolls back.
         * 4. A later store writer sees the committed row inside the lock and
         *    skips, so nothing bumps the revision.
         *
         * Eight store writers in turn on a second list keep the aggregate
         * assertions of the Python test: that is the order the list lock gives
         * concurrent writers in production.
         */
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        [$lid] = ListsItemsStoreTestHelpers::newList($store);
        $late = ApiTestCase::secondConnection();

        $late->beginTransaction();
        try {
            expect($late->fetchAllAssociative('SELECT id FROM items WHERE list_id = ? AND text_key = ?', [$lid, 'milch']))->toBe([]);
            [$created, $skipped, $rev] = $store->addItems($lid, [['Milch', null]], null, $now);
            expect(ListsItemsStoreTestHelpers::items($created))->toHaveCount(1);
            expect($skipped)->toBe(0);
            expect($rev)->toBe(1);
            $count = $late->fetchOne('SELECT COUNT(*) FROM items WHERE list_id = ?', [$lid]);
            if (!\is_numeric($count)) {
                Assert::fail('Expected a row count, got '.get_debug_type($count));
            }
            $position = (int) $count;
            expect(fn () => $late->executeStatement(
                'INSERT INTO items (list_id, text, text_key, created_at, done, position, rev) VALUES (?, ?, ?, ?, 0, ?, 1)',
                [$lid, 'Milch', 'milch', $now, $position],
            ))->toThrow(UniqueConstraintViolationException::class);
        } finally {
            $late->rollBack();
        }
        expect($store->addItems($lid, [['Milch', null]], null, $now))->toBe([[], 1, 1]);
        expect($store->revision($lid))->toBe(1);

        [$other] = ListsItemsStoreTestHelpers::newList($store);
        $results = [];
        for ($i = 0; $i < 8; ++$i) {
            $results[] = $store->addItems($other, [['Milch', null]], null, $now);
        }
        $createdOf = static fn (mixed $result): int => \is_array($result) && \is_array($result[0] ?? null) ? \count($result[0]) : 0;
        $skippedOf = static fn (mixed $result): int => \is_array($result) && \is_int($result[1] ?? null) ? $result[1] : 0;
        expect(array_sum(array_map($createdOf, $results)))->toBe(1);
        expect(array_sum(array_map($skippedOf, $results)))->toBe(7);
        // distinct revisions for distinct writes, final one matches the list
        expect($store->revision($other))->toBe(1);
    });

    it('test_ids_never_reused — ids of a deleted list and a deleted item are not reused', function (): void {
        $store = ListsItemsStoreTestHelpers::store();
        $now = ListsItemsStoreTestHelpers::NOW;
        [$old] = ListsItemsStoreTestHelpers::newList($store, 'Test', $now - 31 * 86400);
        [$created] = $store->addItems($old, [['Milch', null]], null, $now);
        $item = ListsItemsStoreTestHelpers::items($created)[0];
        $store->deleteItem($old, ListsItemsStoreTestHelpers::itemId($item), $now);
        expect($store->deleteExpired($now, 30, 90))->toBe([$old]);
        [$new] = ListsItemsStoreTestHelpers::newList($store);
        expect($new)->toBeGreaterThan($old);
        [$created] = $store->addItems($new, [['Milch', null]], null, $now);
        expect(ListsItemsStoreTestHelpers::itemId(ListsItemsStoreTestHelpers::items($created)[0]))->toBeGreaterThan(ListsItemsStoreTestHelpers::itemId($item));
    });
});
