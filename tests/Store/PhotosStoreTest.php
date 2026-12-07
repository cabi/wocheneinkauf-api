<?php

declare(strict_types=1);

use App\Emoji\EmojiResolver;
use App\Exception\LabelRequired;
use App\Exception\NotAPhoto;
use App\Exception\PhotoLimitReached;
use App\Exception\PhotoNotFound;
use App\Exception\ThumbnailExists;
use App\Store\Store;
use App\Tests\ApiTestCase;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPUnit\Framework\Assert;

/**
 * Ports of the photo rows of tests/test_store.py (wocheneinkauf-api-docker):
     *
 * - test_schema_photos_table (test_store.py:230)
 * - test_photos (test_store.py:243)
 * - test_add_photo_persist_and_limit (test_store.py:266)
 * - test_set_thumb (test_store.py:293)
 * - test_add_photo_item_reuses_and_unorphans (test_store.py:313)
 * - test_delete_orphans_only_unused_unremembered_photos (test_store.py:342)
 * - test_update_item_persist (test_store.py:362)
 * - test_update_item_persist_limit (test_store.py:390)
 * - test_rename_photo (test_store.py:405)
 * - test_forget_photo (test_store.py:427)
 * - test_delete_orphaned_photos (test_store.py:444)
 * - test_list_delete_cascades_photos (test_store.py:459)
 * - test_invalid_image_name_rejected (test_store.py:474)
 * - test_remove_photo_files (test_store.py:487)
 * - test_set_thumb_refuses_orphaned_photos (test_store.py:639)
 * - test_set_thumb_places_the_file_inside_the_transaction (test_store.py:650)
 * - test_label_keeps_the_emoji_for_reuse (test_store.py:669)
     *
 * Python `app.store.Store` -> PHP `App\Store\Store` from the test container,
 * called with the Python method names in camelCase and the same parameters
 * in the same order (a keyword argument becomes a trailing parameter):
     *
 * - image_path(list_id, name) -> imagePath(): string
 * - thumb_path(list_id, name) -> thumbPath(): string
 * - add_photo(list_id, caption, emoji, author, name, now, persist=False,
 *   max_persistent=0) -> addPhoto(): [item, revision, limit_reached]
 * - add_photo_item(list_id, photo_id, text_emoji, author, now, resolve) ->
 *   addPhotoItem(): [item, revision]
 * - add_items(list_id, resolved, author, now) -> addItems():
 *   [created, skipped, revision]
 * - update_item(list_id, item_id, text_emoji, done, persist=None,
 *   max_persistent=0) -> updateItem(): the item
 * - delete_item(list_id, item_id, now) -> deleteItem(): int (the new revision)
 * - delete_done(list_id, now) -> deleteDone(): [removed, revision]
 * - set_thumb(list_id, photo_id, place=None) -> setThumb(): [name, revision]
 * - photo_file(list_id, name) -> photoFile(): bool|null
 * - rename_photo(list_id, photo_id, text, emoji) -> renamePhoto():
 *   [photo, revision]
 * - forget_photo(list_id, photo_id, now) -> forgetPhoto(): int (the new
 *   revision)
 * - revision(list_id) -> revision(): ?int
 * - delete_expired(now, empty_days, idle_days) -> deleteExpired(): list ids
 * - delete_orphaned_photos(before) -> deleteOrphanedPhotos(): [list_id, name]
 *   pairs
 * - remove_photo_files(pairs) -> removePhotoFiles(): void
     *
 * Conventions of the port: a Python tuple is a positional PHP array, so
 * `("", None)` is `['', null]` and `get_list()` returns
 * `[name, items, photos, revision]`. A dict is an associative array with the
 * keys of the Python dict in the same order (item: id, text, emoji,
 * created_at, author, done, photo, link, note, rev; photo: id, name, label,
 * thumb, created_at). The image directory is `WOCHENEINKAUF_IMAGES`
 * (`tmp_path / "images"` in Python), a list directory inside it is
 * `{images}/{list_id}`.
     *
 * `resolve` is the `app.emojis.resolve` of the port, `EmojiResolver::resolve()`:
 * `(label) -> [text, emoji]`. It comes from the test container, because the
 * assertions here depend on the real emoji resolution ("🍞 Brot" resolves to
 * "Brot" with the emoji 🍞). `place` is the callable of `set_thumb()` that
 * moves the finished thumbnail into place: `(name) -> void`.
     *
 * Python store exceptions -> PHP exceptions: `NotFound("photo")` ->
 * `App\Exception\PhotoNotFound`, `Conflict("thumb")` -> `ThumbnailExists`,
 * `PhotoLimit` -> `PhotoLimitReached`, `LabelRequired` ->
 * `App\Exception\LabelRequired`, `NotAPhoto` -> `App\Exception\NotAPhoto`,
 * the built-in `ValueError` (invalid image name) -> `\ValueError`. The
 * `OSError("disk full")` that the pytest suite raises from `place` has no PHP
 * counterpart, so the failing `place` callable of this file throws a
 * `\RuntimeException` instead; setThumb() must let it escape unchanged.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class PhotosStoreTestHelpers
{
    public const NOW = 1_800_000_000;
    public const DAY = 86_400;

    public const IMG_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg';
    public const IMG_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg';
    public const IMG_C = 'cccccccccccccccccccccccccccccccc.jpg';
    public const IMG_D = 'dddddddddddddddddddddddddddddddd.jpg';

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
        $id = $store->createList($key, $name, $now);
        Assert::assertIsInt($id);

        return [$id, $key];
    }

    /**
     * `resolve` from app.emojis, as the store methods of this file receive it.
     *
     * @return Closure(string): array{string, ?string}
     */
    public static function resolve(): Closure
    {
        $resolver = ApiTestCase::serviceContainer()->get(EmojiResolver::class);
        if (!$resolver instanceof EmojiResolver) {
            Assert::fail('Expected the service '.EmojiResolver::class.' in the test container');
        }

        return $resolver->resolve(...);
    }

    /**
     * `PRAGMA table_info(<table>)` of the pytest suite: the column names of
     * a table in their declared order.
     *
     * @return array<int, mixed>
     */
    public static function columns(string $table): array
    {
        $rows = ApiTestCase::secondConnection()->fetchAllNumeric(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$table],
        );

        return array_map(static fn (array $row): mixed => $row[0], $rows);
    }

    /**
     * `photo_rows()` of test_store.py: [id, list_id, name, has_thumb, label,
     * persistent, orphaned_at] of every photo, ordered by id. Integer columns
     * come back as int, NULL as null.
     *
     * @return array<int, array<int, mixed>>
     */
    public static function rows(): array
    {
        return ApiTestCase::secondConnection()->fetchAllNumeric(
            'SELECT id, list_id, name, has_thumb, label, persistent, orphaned_at FROM photos ORDER BY id',
        );
    }

    /**
     * `get_list()` with items and photos checked to be lists of objects:
     * [name, items, photos, revision].
     *
     * @return array{mixed, array<int, array<string, mixed>>, array<int, array<string, mixed>>, mixed}
     */
    public static function getList(Store $store, int $listId): array
    {
        [$name, $items, $photos, $revision] = $store->getList($listId);

        return [$name, self::objects($items), self::objects($photos), $revision];
    }

    /** The image directory of the test run (`tmp_path / "images"` in Python). */
    public static function imagesDir(): string
    {
        $dir = $_ENV['WOCHENEINKAUF_IMAGES'] ?? null;
        Assert::assertIsString($dir);

        return rtrim($dir, '/');
    }

    /**
     * Every element of a list, each one checked to be an array with the keys
     * of the Python dict.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function objects(mixed $list): array
    {
        if (!\is_array($list)) {
            Assert::fail('Expected a list of rows, got '.get_debug_type($list));
        }

        return array_map(self::object(...), array_values($list));
    }

    /**
     * One row (a dict of the Python store), its keys checked to be strings.
     *
     * @return array<string, mixed>
     */
    public static function object(mixed $value): array
    {
        if (!\is_array($value)) {
            Assert::fail('Expected a row, got '.get_debug_type($value));
        }

        $object = [];
        foreach ($value as $key => $member) {
            Assert::assertIsString($key);
            $object[$key] = $member;
        }

        return $object;
    }

    /** One member of a row (`item["key"]` in Python); the key must exist. */
    public static function member(mixed $row, string $key): mixed
    {
        $object = self::object($row);
        Assert::assertArrayHasKey($key, $object);

        return $object[$key];
    }

    /** The first element of a list (`(x,) = ...` in Python). */
    public static function first(mixed $list): mixed
    {
        if (!\is_array($list) || !\array_key_exists(0, $list)) {
            Assert::fail('Expected a list with a first element, got '.get_debug_type($list));
        }

        return $list[0];
    }

    /**
     * The `photo` object of an item: `{id, name, thumb}`.
     *
     * @return array{id: int, name: string, thumb: bool}
     */
    public static function photo(mixed $item): array
    {
        $photo = self::object(self::member($item, 'photo'));
        $id = $photo['id'] ?? null;
        Assert::assertIsInt($id);
        $name = $photo['name'] ?? null;
        Assert::assertIsString($name);
        $thumb = $photo['thumb'] ?? null;
        Assert::assertIsBool($thumb);

        return ['id' => $id, 'name' => $name, 'thumb' => $thumb];
    }

    /** The id of a row (`item["id"]` in Python). */
    public static function itemId(mixed $row): int
    {
        $id = self::member($row, 'id');
        Assert::assertIsInt($id);

        return $id;
    }

    /** The id of the photo of an item (`item["photo"]["id"]` in Python). */
    public static function photoId(mixed $item): int
    {
        return self::photo($item)['id'];
    }

    /**
     * `(item["text"], item["emoji"])`: the pair the pytest assertions compare.
     *
     * @return array{mixed, mixed}
     */
    public static function textEmoji(mixed $item): array
    {
        return [self::member($item, 'text'), self::member($item, 'emoji')];
    }
}

describe('test_store.py', function (): void {
    it('test_schema_photos_table — items has photo_id and photos has the columns of the Python schema in order', function (): void {
        expect(PhotosStoreTestHelpers::columns('items'))->toContain('photo_id');
        expect(PhotosStoreTestHelpers::columns('photos'))->toBe([
            'id', 'list_id', 'name', 'has_thumb', 'label', 'persistent', 'created_at', 'orphaned_at',
        ]);
    });

    it('test_photos — addPhoto() stores a photo item that the library does not list when it is not remembered', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);

        expect($store->imagePath($lid, PhotosStoreTestHelpers::IMG_A))
            ->toBe(PhotosStoreTestHelpers::imagesDir().'/'.$lid.'/'.PhotosStoreTestHelpers::IMG_A)
            ->and($store->thumbPath($lid, PhotosStoreTestHelpers::IMG_A))
            ->toBe(PhotosStoreTestHelpers::imagesDir().'/'.$lid.'/'.str_repeat('a', 32).'.thumb.jpg');

        [$item, $rev, $limited] = $store->addPhoto($lid, 'Dieses Brot', '🍞', 'Anna', PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW);
        expect($rev)->toBe(1)
            ->and($limited)->toBeFalse()
            ->and([
                PhotosStoreTestHelpers::member($item, 'text'),
                PhotosStoreTestHelpers::member($item, 'emoji'),
                PhotosStoreTestHelpers::member($item, 'author'),
                PhotosStoreTestHelpers::member($item, 'done'),
            ])->toBe(['Dieses Brot', '🍞', 'Anna', false]);
        expect(PhotosStoreTestHelpers::member($item, 'photo'))->toBe([
            'id' => PhotosStoreTestHelpers::photoId($item), 'name' => PhotosStoreTestHelpers::IMG_A, 'thumb' => false,
        ]);

        // not remembered: not in the library
        [, $items, $photos] = PhotosStoreTestHelpers::getList($store, $lid);
        expect($items)->toBe([PhotosStoreTestHelpers::object($item)])
            ->and($photos)->toBe([]);

        // photos may share a caption with each other and with a text item
        $store->addPhoto($lid, 'Dieses Brot', '🍞', null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        [$created, $skipped] = $store->addItems($lid, [['Dieses Brot', '🍞']], null, PhotosStoreTestHelpers::NOW);
        expect($created)->toHaveCount(1)
            ->and($skipped)->toBe(0);

        // photo items may drop their caption
        $updated = $store->updateItem($lid, PhotosStoreTestHelpers::itemId($item), ['', null], null);
        expect(PhotosStoreTestHelpers::member($updated, 'text'))->toBe('')
            ->and(PhotosStoreTestHelpers::photo($updated)['name'])->toBe(PhotosStoreTestHelpers::IMG_A);
    });

    it('test_add_photo_persist_and_limit — addPhoto() remembers a photo up to max_persistent and still creates the item over the limit', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);

        [$item, , $limited] = $store->addPhoto($lid, 'Brot', '🍞', null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true, 1);
        expect($limited)->toBeFalse();
        expect(PhotosStoreTestHelpers::getList($store, $lid)[2])->toBe([[
            'id' => PhotosStoreTestHelpers::photoId($item), 'name' => PhotosStoreTestHelpers::IMG_A, 'label' => '🍞 Brot',
            'thumb' => false, 'created_at' => PhotosStoreTestHelpers::NOW,
        ]]);

        // over the limit: the item is created, the photo just not remembered
        [$item2, $rev, $limited] = $store->addPhoto($lid, 'Käse', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW + 1, true, 1);
        expect($limited)->toBeTrue()
            ->and($rev)->toBe(2)
            ->and(PhotosStoreTestHelpers::member($item2, 'text'))->toBe('Käse');
        [, $items, $photos] = PhotosStoreTestHelpers::getList($store, $lid);
        expect($items)->toHaveCount(2)
            ->and(array_column($photos, 'name'))->toBe([PhotosStoreTestHelpers::IMG_A]);

        // 0 = unlimited; newest first
        [, , $limited] = $store->addPhoto($lid, 'Wurst', null, null, PhotosStoreTestHelpers::IMG_C, PhotosStoreTestHelpers::NOW + 2, true);
        expect($limited)->toBeFalse();
        expect(array_column(PhotosStoreTestHelpers::getList($store, $lid)[2], 'label'))->toBe(['Wurst', '🍞 Brot']);

        // remembering needs a label
        expect(fn () => $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_D, PhotosStoreTestHelpers::NOW, true))
            ->toThrow(LabelRequired::class);
    });

    it('test_set_thumb — setThumb() records the thumbnail once and only for a photo of the given list', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$other] = PhotosStoreTestHelpers::newList($store);
        [$item] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW);
        $pid = PhotosStoreTestHelpers::photoId($item);

        expect(fn () => $store->setThumb($other, $pid))->toThrow(PhotoNotFound::class);
        expect(fn () => $store->setThumb($lid, 999))->toThrow(PhotoNotFound::class);
        expect($store->photoFile($lid, PhotosStoreTestHelpers::IMG_A))->toBeFalse();
        expect($store->setThumb($lid, $pid))->toBe([PhotosStoreTestHelpers::IMG_A, 2]);
        expect(fn () => $store->setThumb($lid, $pid))->toThrow(ThumbnailExists::class);
        expect($store->photoFile($lid, PhotosStoreTestHelpers::IMG_A))->toBeTrue()
            ->and($store->photoFile($other, PhotosStoreTestHelpers::IMG_A))->toBeNull()
            ->and($store->photoFile($lid, PhotosStoreTestHelpers::IMG_B))->toBeNull();
        [, $items, , $rev] = PhotosStoreTestHelpers::getList($store, $lid);
        expect(PhotosStoreTestHelpers::photo($items[0])['thumb'])->toBeTrue()
            ->and($rev)->toBe(2);
    });

    it('test_add_photo_item_reuses_and_unorphans — addPhotoItem() reuses the label of a remembered photo and un-orphans an unremembered one', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$other] = PhotosStoreTestHelpers::newList($store);
        $resolve = PhotosStoreTestHelpers::resolve();
        [$item] = $store->addPhoto($lid, 'Brot', '🍞', null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        $pid = PhotosStoreTestHelpers::photoId($item);

        // text defaults to the label, emoji resolved again
        [$again, $rev] = $store->addPhotoItem($lid, $pid, null, 'Ben', PhotosStoreTestHelpers::NOW + 1, $resolve);
        expect(PhotosStoreTestHelpers::textEmoji($again))->toBe(['Brot', '🍞'])
            ->and(PhotosStoreTestHelpers::member($again, 'author'))->toBe('Ben')
            ->and(PhotosStoreTestHelpers::member($again, 'photo'))->toBe(PhotosStoreTestHelpers::member($item, 'photo'))
            ->and(PhotosStoreTestHelpers::itemId($again))->not->toBe(PhotosStoreTestHelpers::itemId($item))
            ->and($rev)->toBe(2);

        // explicit text wins; photo items are not unique
        [$third] = $store->addPhotoItem($lid, $pid, ['Vollkornbrot', null], null, PhotosStoreTestHelpers::NOW, $resolve);
        expect(PhotosStoreTestHelpers::member($third, 'text'))->toBe('Vollkornbrot');

        // photo of another list / unknown photo
        expect(fn () => $store->addPhotoItem($other, $pid, null, null, PhotosStoreTestHelpers::NOW, $resolve))->toThrow(PhotoNotFound::class);
        expect(fn () => $store->addPhotoItem($lid, 999, null, null, PhotosStoreTestHelpers::NOW, $resolve))->toThrow(PhotoNotFound::class);

        // un-orphan: delete the only item of an unremembered photo, re-add it
        [$tmp] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        $store->deleteItem($lid, PhotosStoreTestHelpers::itemId($tmp), PhotosStoreTestHelpers::NOW);
        expect(PhotosStoreTestHelpers::rows()[1][6])->not->toBeNull();
        [$back] = $store->addPhotoItem($lid, PhotosStoreTestHelpers::photoId($tmp), ['', null], null, PhotosStoreTestHelpers::NOW, $resolve);
        expect(PhotosStoreTestHelpers::textEmoji($back))->toBe(['', null]);
        expect(PhotosStoreTestHelpers::rows()[1][6])->toBeNull();

        // unremembered photo without text: "" (label is NULL)
        [$unlabeled] = $store->addPhotoItem($lid, PhotosStoreTestHelpers::photoId($tmp), null, null, PhotosStoreTestHelpers::NOW, $resolve);
        expect(PhotosStoreTestHelpers::member($unlabeled, 'text'))->toBe('');
    });

    it('test_delete_orphans_only_unused_unremembered_photos — deleting and clearing items orphans only photos that no item uses and nobody remembers', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        $resolve = PhotosStoreTestHelpers::resolve();
        [$kept] = $store->addPhoto($lid, 'Brot', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        [$loose] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        [$twin] = $store->addPhotoItem($lid, PhotosStoreTestHelpers::photoId($loose), null, null, PhotosStoreTestHelpers::NOW, $resolve);
        expect($store->deleteItem($lid, PhotosStoreTestHelpers::itemId($kept), PhotosStoreTestHelpers::NOW))->toBe(4);

        // remembered: stays
        expect(PhotosStoreTestHelpers::rows()[0][6])->toBeNull();
        $store->deleteItem($lid, PhotosStoreTestHelpers::itemId($loose), PhotosStoreTestHelpers::NOW);

        // still used by twin
        expect(PhotosStoreTestHelpers::rows()[1][6])->toBeNull();
        $store->updateItem($lid, PhotosStoreTestHelpers::itemId($twin), null, true);
        [$text] = $store->addItems($lid, [['Milch', null]], null, PhotosStoreTestHelpers::NOW);
        $store->updateItem($lid, PhotosStoreTestHelpers::itemId(PhotosStoreTestHelpers::first($text)), null, true);
        expect($store->deleteDone($lid, PhotosStoreTestHelpers::NOW))->toBe([2, 9]);
        $rows = PhotosStoreTestHelpers::rows();
        expect($rows[0][6])->toBeNull()
            ->and($rows[1][6])->toBe(PhotosStoreTestHelpers::NOW);
    });

    it('test_update_item_persist — updateItem(persist) remembers a photo item with a label and forgets it again', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$item] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW);
        [$text] = $store->addItems($lid, [['Milch', null]], null, PhotosStoreTestHelpers::NOW);
        $itemId = PhotosStoreTestHelpers::itemId($item);

        expect(fn () => $store->updateItem($lid, PhotosStoreTestHelpers::itemId(PhotosStoreTestHelpers::first($text)), null, null, true))->toThrow(NotAPhoto::class);
        expect(fn () => $store->updateItem($lid, $itemId, null, null, true))->toThrow(LabelRequired::class);
        expect(fn () => $store->updateItem($lid, $itemId, ['', null], null, true))->toThrow(LabelRequired::class);

        // label = the text after this PATCH's change
        $updated = $store->updateItem($lid, $itemId, ['Lasagne', null], null, true);
        expect(PhotosStoreTestHelpers::member($updated, 'text'))->toBe('Lasagne');
        [, , $photos, $rev] = PhotosStoreTestHelpers::getList($store, $lid);
        expect(array_map(
            static fn (array $photo): array => [$photo['id'], $photo['label']],
            $photos,
        ))->toBe([[PhotosStoreTestHelpers::photoId($item), 'Lasagne']]);
        expect($rev)->toBe(3);

        // already remembered: editing the item's text keeps the label
        $store->updateItem($lid, $itemId, ['Omas Lasagne', null], null, true);
        expect(PhotosStoreTestHelpers::member(PhotosStoreTestHelpers::getList($store, $lid)[2][0], 'label'))->toBe('Lasagne');

        // forget via the item
        $store->updateItem($lid, $itemId, null, null, false);
        expect(PhotosStoreTestHelpers::getList($store, $lid)[2])->toBe([]);
        $row = PhotosStoreTestHelpers::rows()[0];
        expect([$row[4], $row[5], $row[6]])->toBe([null, 0, null]); // used by the item: not orphaned

        // persist=False on an unremembered photo is fine
        $store->updateItem($lid, $itemId, null, null, false);
    });

    it('test_update_item_persist_limit — updateItem(persist) raises PhotoLimit over max_persistent and changes nothing', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        $store->addPhoto($lid, 'Brot', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        [$item] = $store->addPhoto($lid, 'Käse', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        $itemId = PhotosStoreTestHelpers::itemId($item);
        $rev = $store->revision($lid);

        expect(fn () => $store->updateItem($lid, $itemId, ['Bergkäse', null], null, true, 1))->toThrow(PhotoLimitReached::class);

        // nothing changed
        expect($store->revision($lid))->toBe($rev);
        expect(PhotosStoreTestHelpers::member(PhotosStoreTestHelpers::getList($store, $lid)[1][1], 'text'))->toBe('Käse');
        $store->updateItem($lid, $itemId, null, null, true, 2);
        expect(PhotosStoreTestHelpers::getList($store, $lid)[2])->toHaveCount(2);
    });

    it('test_rename_photo — renamePhoto() gives a remembered photo a new label and renames the items that use it', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$other] = PhotosStoreTestHelpers::newList($store);
        $resolve = PhotosStoreTestHelpers::resolve();
        [$item] = $store->addPhoto($lid, 'Brot', '🍞', null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        $pid = PhotosStoreTestHelpers::photoId($item);
        $store->addPhotoItem($lid, $pid, ['Anderer Text', null], null, PhotosStoreTestHelpers::NOW, $resolve);
        $store->addItems($lid, [['Milch', '🥛']], null, PhotosStoreTestHelpers::NOW);
        [$photo, $rev] = $store->renamePhoto($lid, $pid, 'Käse', '🧀');
        expect($photo)->toBe([
            'id' => $pid, 'name' => PhotosStoreTestHelpers::IMG_A, 'label' => '🧀 Käse', 'thumb' => false, 'created_at' => PhotosStoreTestHelpers::NOW,
        ]);
        expect($rev)->toBe(4);
        [, $items, $photos] = PhotosStoreTestHelpers::getList($store, $lid);
        expect(array_map(PhotosStoreTestHelpers::textEmoji(...), $items))->toBe([['Käse', '🧀'], ['Käse', '🧀'], ['Milch', '🥛']]);
        expect($photos)->toBe([PhotosStoreTestHelpers::object($photo)]);

        // renamed photo items do not collide with a text item of the same name
        $store->renamePhoto($lid, $pid, 'Milch', '🥛');
        expect(fn () => $store->renamePhoto($other, $pid, 'x', null))->toThrow(PhotoNotFound::class);
        [$loose] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        expect(fn () => $store->renamePhoto($lid, PhotosStoreTestHelpers::photoId($loose), 'x', null))->toThrow(PhotoNotFound::class);
    });

    it('test_forget_photo — forgetPhoto() un-remembers a photo and orphans it when no item uses it', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$used] = $store->addPhoto($lid, 'Brot', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        [$unused] = $store->addPhoto($lid, 'Käse', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW, true);
        $store->deleteItem($lid, PhotosStoreTestHelpers::itemId($unused), PhotosStoreTestHelpers::NOW);
        expect(PhotosStoreTestHelpers::rows()[1][6])->toBeNull(); // remembered: not orphaned
        expect($store->forgetPhoto($lid, PhotosStoreTestHelpers::photoId($used), PhotosStoreTestHelpers::NOW))->toBe(4);
        expect($store->forgetPhoto($lid, PhotosStoreTestHelpers::photoId($unused), PhotosStoreTestHelpers::NOW))->toBe(5);
        $rows = PhotosStoreTestHelpers::rows();
        expect(array_map(static fn (array $row): array => [$row[4], $row[5]], $rows))->toBe([[null, 0], [null, 0]]);
        expect($rows[0][6])->toBeNull()        // an item still uses it
            ->and($rows[1][6])->not->toBeNull(); // no item: orphaned
        expect(PhotosStoreTestHelpers::getList($store, $lid)[2])->toBe([]);
        // not remembered any more
        expect(fn () => $store->forgetPhoto($lid, PhotosStoreTestHelpers::photoId($used), PhotosStoreTestHelpers::NOW))->toThrow(PhotoNotFound::class);
    });

    it('test_delete_orphaned_photos — deleteOrphanedPhotos() removes the photos orphaned before the given time, without a revision bump', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$item] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW);
        $store->setThumb($lid, PhotosStoreTestHelpers::photoId($item));
        $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        $store->deleteItem($lid, PhotosStoreTestHelpers::itemId($item), PhotosStoreTestHelpers::NOW);
        $rows = PhotosStoreTestHelpers::rows();
        $rows = PhotosStoreTestHelpers::rows();
        expect($rows)->toHaveCount(2); // IMG_A (orphaned) and IMG_B (still used)
        $byName = array_column($rows, null, 2);
        Assert::assertArrayHasKey(PhotosStoreTestHelpers::IMG_A, $byName);
        $orphanedAt = $byName[PhotosStoreTestHelpers::IMG_A][6];
        Assert::assertIsInt($orphanedAt);
        $rev = $store->revision($lid);
        expect($store->deleteOrphanedPhotos($orphanedAt))->toBe([]);
        expect($store->deleteOrphanedPhotos($orphanedAt + 1))->toBe([[$lid, PhotosStoreTestHelpers::IMG_A]]);
        expect(array_map(static fn (array $row): mixed => $row[2], PhotosStoreTestHelpers::rows()))->toBe([PhotosStoreTestHelpers::IMG_B]);

        // invisible to clients: no revision bump
        expect($store->revision($lid))->toBe($rev);
    });

    it('test_list_delete_cascades_photos — deleting an expired list deletes its photos with it', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store, 'Test', PhotosStoreTestHelpers::NOW - 31 * PhotosStoreTestHelpers::DAY);
        $store->addPhoto($lid, 'Brot', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        [$loose] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        $store->deleteItem($lid, PhotosStoreTestHelpers::itemId($loose), PhotosStoreTestHelpers::NOW);

        // pytest updates the row through its own sqlite connection
        ApiTestCase::secondConnection()->executeStatement(
            'UPDATE lists SET last_access_at = ?',
            [PhotosStoreTestHelpers::NOW - 91 * PhotosStoreTestHelpers::DAY],
        );
        expect($store->deleteExpired(PhotosStoreTestHelpers::NOW, 30, 90))->toBe([$lid]);
        expect(PhotosStoreTestHelpers::rows())->toBe([]);
    });

    it('test_invalid_image_name_rejected — paths, addPhoto() and photoFile() reject an image name outside [0-9a-f]{32}.jpg', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        foreach (['../x.jpg', str_repeat('A', 32).'.jpg', str_repeat('a', 31).'.jpg', str_repeat('a', 32).'.png', str_repeat('a', 32).'.thumb.jpg'] as $bad) {
            expect(fn () => $store->imagePath($lid, $bad))->toThrow(ValueError::class);
            expect(fn () => $store->thumbPath($lid, $bad))->toThrow(ValueError::class);
            expect(fn () => $store->addPhoto($lid, '', null, null, $bad, PhotosStoreTestHelpers::NOW))->toThrow(ValueError::class);
            expect($store->photoFile($lid, $bad))->toBeNull();
        }
    });

    it('test_remove_photo_files — removePhotoFiles() deletes the image and the thumbnail of each pair and skips invalid names', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        $path = $store->imagePath($lid, PhotosStoreTestHelpers::IMG_A);
        $thumb = $store->thumbPath($lid, PhotosStoreTestHelpers::IMG_A);
        ApiTestCase::assertTrue(mkdir(\dirname($path), 0777, true), "Expected the directory of $path to be created");
        file_put_contents($path, "\xff\xd8\xff");
        file_put_contents($thumb, "\xff\xd8\xff");
        $store->removePhotoFiles([
            [$lid, PhotosStoreTestHelpers::IMG_A], [$lid, PhotosStoreTestHelpers::IMG_B], [$lid, '../../etc/passwd'],
        ]);
        expect(file_exists($path))->toBeFalse()
            ->and(file_exists($thumb))->toBeFalse();
    });

    it('test_set_thumb_refuses_orphaned_photos — setThumb() raises NotFound for a photo without items', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$item] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW);
        $store->deleteItem($lid, PhotosStoreTestHelpers::itemId($item), PhotosStoreTestHelpers::NOW);
        $rev = $store->revision($lid);
        expect(fn () => $store->setThumb($lid, PhotosStoreTestHelpers::photoId($item)))->toThrow(PhotoNotFound::class);
        expect($store->photoFile($lid, PhotosStoreTestHelpers::IMG_A))->toBeFalse()
            ->and($store->revision($lid))->toBe($rev);
    });

    it('test_set_thumb_places_the_file_inside_the_transaction — setThumb() calls place() inside the transaction and rolls back when the move fails', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        [$item] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW);
        $pid = PhotosStoreTestHelpers::photoId($item);

        // Failure injection, as in pytest: the `place` callable fails the way
        // a move of the thumbnail file fails (`OSError("disk full")` there).
        $broken = static function (string $name): never {
            throw new RuntimeException("disk full: cannot move the thumbnail $name into place");
        };
        expect(fn () => $store->setThumb($lid, $pid, $broken))->toThrow(RuntimeException::class);

        // rolled back: no thumbnail recorded, no bump, a retry is not a 409
        expect($store->photoFile($lid, PhotosStoreTestHelpers::IMG_A))->toBeFalse()
            ->and($store->revision($lid))->toBe(1);

        $placed = [];
        $move = static function (string $name) use (&$placed): void {
            $placed[] = $name;
        };
        expect($store->setThumb($lid, $pid, $move))->toBe([PhotosStoreTestHelpers::IMG_A, 2]);
        expect($placed)->toBe([PhotosStoreTestHelpers::IMG_A]);
        expect($store->photoFile($lid, PhotosStoreTestHelpers::IMG_A))->toBeTrue();
    });

    it('test_label_keeps_the_emoji_for_reuse — a remembered photo keeps its emoji for the label of re-added and remembered items', function (): void {
        $store = PhotosStoreTestHelpers::store();
        [$lid] = PhotosStoreTestHelpers::newList($store);
        $resolve = PhotosStoreTestHelpers::resolve();

        // typed custom emoji: resolve("🦄 Käse") = ("Käse", "🦄")
        [$item] = $store->addPhoto($lid, 'Käse', '🦄', null, PhotosStoreTestHelpers::IMG_A, PhotosStoreTestHelpers::NOW, true);
        expect(PhotosStoreTestHelpers::member(PhotosStoreTestHelpers::getList($store, $lid)[2][0], 'label'))->toBe('🦄 Käse');
        [$again] = $store->addPhotoItem($lid, PhotosStoreTestHelpers::photoId($item), null, null, PhotosStoreTestHelpers::NOW, $resolve);
        expect(PhotosStoreTestHelpers::textEmoji($again))->toBe(['Käse', '🦄']);

        // remembered via PATCH: label from the item's emoji + (new) text
        [$other] = $store->addPhoto($lid, '', null, null, PhotosStoreTestHelpers::IMG_B, PhotosStoreTestHelpers::NOW);
        $store->updateItem($lid, PhotosStoreTestHelpers::itemId($other), $resolve('🦄 Gouda'), null, true);
        expect(array_column(PhotosStoreTestHelpers::getList($store, $lid)[2], 'label'))->toBe(['🦄 Gouda', '🦄 Käse']);

        // without an emoji the label is the text
        $store->addPhoto($lid, 'Xyzzy', null, null, PhotosStoreTestHelpers::IMG_C, PhotosStoreTestHelpers::NOW + 1, true);
        expect(PhotosStoreTestHelpers::member(PhotosStoreTestHelpers::getList($store, $lid)[2][0], 'label'))->toBe('Xyzzy');
    });
});
