<?php

declare(strict_types=1);

use App\Cleanup\CleanupService;
use App\Store\Store;
use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/*
 * Ports of the pytest tests for transfers and undo. Every description starts
 * with the name of the pytest function. A Python dict comparison becomes
 * assertSame(), which also compares the key order of the decoded JSON.
 *
 * - test_undo_unorphans_the_photo: test_api.py:436
 *
 * test_transfers.py:
 * - test_transfer_preserves_identity_metadata_done_and_undo_restores_edit: test_transfers.py:38
 * - test_duplicate_target_does_not_edit_or_remove_source: test_transfers.py:57
 * - test_stale_editor_does_not_overwrite_another_clients_change: test_transfers.py:66
 * - test_retry_and_undo_are_idempotent: test_transfers.py:75
 * - test_undo_does_not_overwrite_target_edits: test_transfers.py:90
 * - test_both_codes_required_and_same_list_rejected: test_transfers.py:101
 * - test_photo_copy_keeps_source_library_and_shared_photo_and_undo: test_transfers.py:108
 * - test_receipt_cannot_be_used_with_another_destination: test_transfers.py:133
 * - test_undo_restores_the_original_position: test_transfers.py:141
 * - test_expired_receipt_rejects_undo_and_is_cleaned: test_transfers.py:151
 * - test_copy_failure_rolls_back_database_and_new_files: test_transfers.py:170
 * - test_native_client_may_omit_null_snapshot_fields: test_transfers.py:206
 * - test_cancellation_reported_after_commit_does_not_delete_committed_photo: test_transfers.py:212
 * - test_undo_restores_order_after_an_earlier_transfer_left_a_gap: test_transfers.py:233
 * - test_original_photo_remains_available_if_orphaned_later: test_transfers.py:244
 *   (parametrized with shared False and True, here shared0 and shared1)
 *
 * test_transfers.py:189 (test_migration_preserves_lists_from_released_schema)
 * sends no request and lives in tests/Store/TransfersStoreTest.php.
 *
 * test_notes.py:
 * - test_transfer_keeps_and_edits_the_note_and_undo_restores_it: test_notes.py:99
 * - test_transfer_snapshot_without_note_from_older_clients: test_notes.py:115
 * - test_transfer_snapshot_with_a_stale_note_is_rejected: test_notes.py:124
 *
 * Mapping from the Python helpers:
 * - setup_item() -> transfersSetupItem()
 * - body() -> transfersPayload()
 * - bare() / bare_all() -> transfersBare() / transfersBareAll()
 * - snapshot() -> transfersSnapshot()
 * - transfer() / undo() -> transfersTransfer() / transfersUndo()
 * - upload() (test_api.py) -> transfersUpload()
 *
 * Mapping from the Python store and cleanup calls:
 * - `store.write()` with `UPDATE item_transfers SET created_at=0` ->
 *   ApiTestCase::secondConnection()
 * - `run_once(store, notifier, settings, now)` -> CleanupService::runOnce(int $now)
 * - `store.delete_orphaned_photos(before)` -> Store::deleteOrphanedPhotos(int $before)
 * - `store.image_path(list_id, name)` -> Store::imagePath(int $listId, string $name)
 * - `int(time.time())` -> the frozen clock of mockTime(), read with transfersNow()
 * - the patched shutil.copyfile that fails for thumbnails -> the source
 *   thumbnail is replaced by a dangling symlink, so copying it fails
 */

describe('test_api.py', function (): void {
    it('test_undo_unorphans_the_photo — cleanup keeps a photo that an item uses again and deletes it after the item is gone', function (): void {
        $now = transfersNow();
        $code = ApiTestCase::createList();
        $item = transfersNewItem(transfersUpload($code, 'Lasagne'));
        $photo = transfersPhoto($item);

        ApiTestCase::request('DELETE', '/items/'.transfersId($item), ['headers' => ApiTestCase::h($code)]);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['photo_id' => $photo['id'], 'text' => 'Lasagne'], 'headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 200);

        // un-orphaned: cleanup far in the future keeps it
        transfersService(CleanupService::class)->runOnce($now + 86400);
        $listId = transfersInt(ApiTestCase::secondConnection()->fetchOne('SELECT id FROM lists'));
        $path = transfersString(transfersService(Store::class)->imagePath($listId, $photo['name']));
        expect(is_file($path))->toBeTrue();

        // delete again, cleanup after the grace time: gone, undo fails
        $readded = transfersNewItem(transfersJson($response));
        ApiTestCase::request('DELETE', '/items/'.transfersId($readded), ['headers' => ApiTestCase::h($code)]);
        transfersService(CleanupService::class)->runOnce($now + 61 * 60);
        expect(file_exists($path))->toBeFalse();

        $response = ApiTestCase::request('POST', '/items', ['json' => ['photo_id' => $photo['id']], 'headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($response, 404);
        ApiTestCase::assertDetail($response, 'photo not found');

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/images/'.$photo['name'], ['headers' => ApiTestCase::h($code)]), 404);
    });
});

describe('test_transfers.py', function (): void {
    it('test_transfer_preserves_identity_metadata_done_and_undo_restores_edit — a moved item keeps its metadata and the done flag, and undo restores the edited text', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        transfersPatch($source, transfersId($item), ['done' => true]);
        $item = transfersNth(transfersItems($source), 0);
        $payload = transfersPayload($item, ['text' => '👕 Hemd, blau']);
        $beforeSource = transfersSnapshot($source);
        $beforeTarget = transfersSnapshot($target);

        $response = transfersTransfer($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($response, 200);

        $moved = transfersItems($target);
        ApiTestCase::assertCount(1, $moved);
        ApiTestCase::assertSame(transfersBare(array_merge($item, ['text' => 'Hemd, blau', 'emoji' => '👕'])), transfersBare(transfersNth($moved, 0)));
        ApiTestCase::assertSame(transfersField(transfersSnapshot($target), 'revision'), transfersField(transfersNth($moved, 0), 'rev'));
        expect(transfersItems($source))->toBe([]);
        ApiTestCase::assertGreaterThan(transfersField($beforeSource, 'revision'), transfersField(transfersSnapshot($source), 'revision'));
        ApiTestCase::assertGreaterThan(transfersField($beforeTarget, 'revision'), transfersField(transfersSnapshot($target), 'revision'));

        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);
        ApiTestCase::assertSame([transfersBare($item)], transfersBareAll(transfersItems($source)));
        expect(transfersItems($target))->toBe([]);
    });

    it('test_duplicate_target_does_not_edit_or_remove_source — a transfer whose new text exists in the target list fails and leaves both lists unchanged', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        transfersAdd($target, ['text' => 'Shirt']);

        $response = transfersTransfer($source, $target, $item, transfersPayload($item, ['text' => 'Shirt']));
        ApiTestCase::assertStatusCode($response, 409);
        ApiTestCase::assertDetail($response, 'transfer_duplicate');
        ApiTestCase::assertSame([transfersBare($item)], transfersBareAll(transfersItems($source)));
        ApiTestCase::assertCount(1, transfersItems($target));
    });

    it('test_stale_editor_does_not_overwrite_another_clients_change — a transfer with an outdated snapshot is rejected and the newer edit stays', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        transfersPatch($source, transfersId($item), ['text' => 'Water']);

        $response = transfersTransfer($source, $target, $item, transfersPayload($item));
        ApiTestCase::assertStatusCode($response, 409);
        ApiTestCase::assertDetail($response, 'transfer_changed');
        ApiTestCase::assertSame('Water', transfersField(transfersNth(transfersItems($source), 0), 'text'));
        expect(transfersItems($target))->toBe([]);
    });

    it('test_retry_and_undo_are_idempotent — sending the same transfer or undo twice answers the same and changes nothing', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        $payload = transfersPayload($item);
        $first = transfersTransfer($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($first, 200);
        $before = transfersSnapshot($target);
        $again = transfersTransfer($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($again, 200);
        ApiTestCase::assertSame(transfersJson($first), transfersJson($again));
        ApiTestCase::assertSame($before, transfersSnapshot($target));

        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);
        $before = transfersSnapshot($source);
        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);
        ApiTestCase::assertSame($before, transfersSnapshot($source));
    });

    it('test_undo_does_not_overwrite_target_edits — undo is rejected after the moved item was edited in the target list', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        $payload = transfersPayload($item);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $item, $payload), 200);
        transfersPatch($target, transfersId($item), ['done' => true]);

        $response = transfersUndo($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($response, 409);
        ApiTestCase::assertDetail($response, 'transfer_changed');
        expect(transfersItems($source))->toBe([]);
        expect(transfersField(transfersNth(transfersItems($target), 0), 'done'))->toBeTrue();
    });

    it('test_both_codes_required_and_same_list_rejected — an unknown list code answers 404 and a transfer into the same list 400', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        ApiTestCase::assertStatusCode(transfersTransfer($source, 'invalid', $item, transfersPayload($item)), 404);
        ApiTestCase::assertStatusCode(transfersTransfer('invalid', $target, $item, transfersPayload($item)), 404);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $source, $item, transfersPayload($item)), 400);
        ApiTestCase::assertSame([transfersBare($item)], transfersBareAll(transfersItems($source)));
    });

    it('test_photo_copy_keeps_source_library_and_shared_photo_and_undo — the photo is copied to the target list with its thumbnail, both lists keep a photo and undo removes the copy', function (): void {
        $source = ApiTestCase::createList();
        $target = ApiTestCase::createList();
        $item = transfersNewItem(transfersUpload($source, 'Milk', ['persist' => 'true', 'author' => 'Alex']));
        $photoId = transfersPhoto($item)['id'];
        transfersPutThumb($source, $photoId);
        transfersAdd($source, ['photo_id' => $photoId, 'text' => 'Other']);
        $item = transfersNth(transfersItems($source), 0);
        $payload = transfersPayload($item, ['text' => 'Shirt', 'persist' => true]);

        $response = transfersTransfer($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($response, 200);

        $destination = transfersSnapshot($target);
        $photo = transfersPhoto(transfersNth(transfersItemsOf($destination), 0));
        ApiTestCase::assertNotSame(transfersPhoto($item)['id'], $photo['id']);
        expect($photo['thumb'])->toBeTrue();
        ApiTestCase::assertSame(ApiTestCase::JPEG, ApiTestCase::request('GET', '/images/'.$photo['name'], ['headers' => ApiTestCase::h($target)])->raw);
        ApiTestCase::assertSame(ApiTestCase::JPEG, ApiTestCase::request('GET', '/images/'.$photo['name'], ['query' => ['size' => 'thumb'], 'headers' => ApiTestCase::h($target)])->raw);
        ApiTestCase::assertCount(1, transfersList(transfersField($destination, 'photos')));
        ApiTestCase::assertCount(1, transfersList(transfersField(transfersSnapshot($source), 'photos')));

        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);

        $restored = transfersSnapshot($source);
        ApiTestCase::assertSame(transfersBare($item), transfersBare(transfersNth(transfersItemsOf($restored), 0)));
        ApiTestCase::assertSame(transfersField($restored, 'revision'), transfersField(transfersNth(transfersItemsOf($restored), 0), 'rev'));
        ApiTestCase::assertCount(2, transfersItemsOf($restored));
        expect(transfersField(transfersSnapshot($target), 'photos'))->toBe([]);
    });

    it('test_receipt_cannot_be_used_with_another_destination — an undo with another target code answers 404 and the item stays in the target list', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        $other = ApiTestCase::createList();
        $payload = transfersPayload($item);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $item, $payload), 200);
        ApiTestCase::assertStatusCode(transfersUndo($source, $other, $item, $payload), 404);
        ApiTestCase::assertCount(1, transfersItems($target));
    });

    it('test_undo_restores_the_original_position — after undo the item is back between its old neighbours', function (): void {
        [$source, $target] = transfersSetupItem('First');
        $middle = transfersNewItem(transfersAdd($source, ['text' => 'Middle']));
        transfersAdd($source, ['text' => 'Last']);
        $payload = transfersPayload($middle);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $middle, $payload), 200);
        transfersAdd($source, ['text' => 'New']);
        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $middle, $payload), 200);
        ApiTestCase::assertSame(['First', 'Middle', 'Last', 'New'], transfersTexts(transfersItems($source)));
    });

    it('test_expired_receipt_rejects_undo_and_is_cleaned — undo answers 409 transfer_expired for a receipt older than an hour and the cleanup deletes it', function (): void {
        $now = transfersNow();
        [$source, $target, $item] = transfersSetupItem();
        $payload = transfersPayload($item);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $item, $payload), 200);

        ApiTestCase::secondConnection()->executeStatement('UPDATE item_transfers SET created_at=0');

        $response = transfersUndo($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($response, 409);
        ApiTestCase::assertDetail($response, 'transfer_expired');

        transfersService(CleanupService::class)->runOnce($now);
        expect(transfersInt(ApiTestCase::secondConnection()->fetchOne('SELECT COUNT(*) FROM item_transfers')))->toBe(0);
        expect(transfersItems($source))->toBe([]);
        ApiTestCase::assertCount(1, transfersItems($target));
    });

    it('test_copy_failure_rolls_back_database_and_new_files — when copying the photo fails the transfer throws and no row and no new file stays', function (): void {
        $source = ApiTestCase::createList();
        $target = ApiTestCase::createList();
        $item = transfersNewItem(transfersUpload($source, 'Milk'));
        transfersPutThumb($source, transfersPhoto($item)['id']);
        $item = transfersNth(transfersItems($source), 0);

        // A directory sits where the thumbnail copy must write, so the thumbnail
        // copy fails after the full image was copied (PHP copy() would follow a
        // dangling symlink and create its target instead of failing).
        $thumbs = transfersGlob(transfersImagesDir().'/*/*.thumb.jpg');
        ApiTestCase::assertCount(1, $thumbs);
        $thumb = transfersString($thumbs[0] ?? null);
        $filesystem = new Filesystem();
        $filesystem->remove($thumb);
        $filesystem->mkdir($thumb);

        $failure = transfersFailure($source, $target, $item, transfersPayload($item));
        // The OSError of the Python test escapes as a server error: neither a PHP
        // error nor a client error satisfies this test.
        expect($failure)->not->toBeInstanceOf(\Error::class);
        if ($failure instanceof HttpExceptionInterface) {
            expect($failure->getStatusCode())->toBeGreaterThanOrEqual(500);
        }

        ApiTestCase::assertSame([transfersBare($item)], transfersBareAll(transfersItems($source)));
        expect(transfersItems($target))->toBe([]);
        ApiTestCase::assertCount(2, transfersGlob(transfersImagesDir().'/*/*.jpg'));
    });

    it('test_native_client_may_omit_null_snapshot_fields — a snapshot without its null fields is accepted', function (): void {
        [$source, $target, $item] = transfersSetupItem('A special item');
        $expected = array_filter($item, static fn (mixed $value): bool => $value !== null);

        $response = transfersTransfer($source, $target, $item, transfersPayload($expected));
        ApiTestCase::assertStatusCode($response, 200);
    });

    it('test_cancellation_reported_after_commit_does_not_delete_committed_photo — a request that fails after the commit leaves the committed photo in place', function (): void {
        $source = ApiTestCase::createList();
        $target = ApiTestCase::createList();
        $item = transfersNewItem(transfersUpload($source, 'Milk'));
        $response = transfersTransfer($source, $target, $item, transfersPayload($item));
        ApiTestCase::assertStatusCode($response, 200);

        $moved = transfersNth(transfersItems($target), 0);
        $image = ApiTestCase::request('GET', '/images/'.transfersPhoto($moved)['name'], ['headers' => ApiTestCase::h($target)]);
        ApiTestCase::assertStatusCode($image, 200);
        ApiTestCase::assertSame(ApiTestCase::JPEG, $image->raw);
    })->skip('The pytest test cancels the request after the commit (asyncio.CancelledError raised by a patched store.write). PHP has no request cancellation, and a test cannot inject a fault between the commit and the return of App\Store\Store.');

    it('test_undo_restores_order_after_an_earlier_transfer_left_a_gap — after undo the item is back in front of its old neighbour', function (): void {
        [$source, $target, $first] = transfersSetupItem('First');
        $middle = transfersNewItem(transfersAdd($source, ['text' => 'Middle']));
        transfersAdd($source, ['text' => 'Last']);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $first, transfersPayload($first)), 200);
        $payload = transfersPayload($middle);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $middle, $payload), 200);
        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $middle, $payload), 200);
        ApiTestCase::assertSame(['Middle', 'Last'], transfersTexts(transfersItems($source)));
    });

    it('test_original_photo_remains_available_if_orphaned_later — undo brings back an original photo that the cleanup deleted meanwhile', function (int $shared): void {
        $now = transfersNow();
        $source = ApiTestCase::createList();
        $target = ApiTestCase::createList();
        $item = transfersNewItem(transfersUpload($source, 'Milk', ['persist' => 'true']));
        $photo = transfersPhoto($item);
        $otherId = 0;
        if ($shared === 1) {
            $otherId = transfersId(transfersNewItem(transfersAdd($source, ['photo_id' => $photo['id'], 'text' => 'Other'])));
        }

        $payload = transfersPayload($item, ['persist' => false]);
        ApiTestCase::assertStatusCode(transfersTransfer($source, $target, $item, $payload), 200);
        ApiTestCase::assertStatusCode(ApiTestCase::request('DELETE', '/photos/'.$photo['id'], ['headers' => ApiTestCase::h($source)]), 200);
        if ($shared === 1) {
            ApiTestCase::assertStatusCode(ApiTestCase::request('DELETE', '/items/'.$otherId, ['headers' => ApiTestCase::h($source)]), 200);
        }

        transfersService(Store::class)->deleteOrphanedPhotos($now + 10);

        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);
        $response = ApiTestCase::request('GET', '/images/'.$photo['name'], ['headers' => ApiTestCase::h($source)]);
        ApiTestCase::assertStatusCode($response, 200);
        ApiTestCase::assertSame(ApiTestCase::JPEG, $response->raw);
    })->with(['shared0' => [0], 'shared1' => [1]]);
});

describe('test_notes.py', function (): void {
    it('test_transfer_keeps_and_edits_the_note_and_undo_restores_it — the note travels with the item, a transfer may edit it and undo restores the old note', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        $item = transfersJson(transfersPatch($source, transfersId($item), ['note' => '1 Liter']));
        $payload = transfersPayload($item);

        $response = transfersTransfer($source, $target, $item, $payload);
        ApiTestCase::assertStatusCode($response, 200);
        ApiTestCase::assertSame('1 Liter', transfersField(transfersResultItem($response), 'note'));
        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);
        ApiTestCase::assertSame('1 Liter', transfersField(transfersNth(transfersItems($source), 0), 'note'));

        $payload = transfersPayload($item, ['note' => '2 Liter']);
        $response = transfersTransfer($source, $target, $item, $payload);
        ApiTestCase::assertSame('2 Liter', transfersField(transfersResultItem($response), 'note'));
        ApiTestCase::assertStatusCode(transfersUndo($source, $target, $item, $payload), 200);
        ApiTestCase::assertSame('1 Liter', transfersField(transfersNth(transfersItems($source), 0), 'note'));
    });

    it('test_transfer_snapshot_without_note_from_older_clients — a snapshot without note and link is accepted and keeps the note', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        $item = transfersJson(transfersPatch($source, transfersId($item), ['note' => '1 Liter']));
        $old = array_diff_key($item, ['note' => true, 'link' => true]);

        $response = transfersTransfer($source, $target, $item, transfersPayload($old));
        ApiTestCase::assertStatusCode($response, 200);
        ApiTestCase::assertSame('1 Liter', transfersField(transfersResultItem($response), 'note'));
    });

    it('test_transfer_snapshot_with_a_stale_note_is_rejected — a snapshot with another note than the item answers 409 transfer_changed', function (): void {
        [$source, $target, $item] = transfersSetupItem();
        $stale = array_merge($item, ['note' => 'anders']);

        $response = transfersTransfer($source, $target, $item, transfersPayload($stale));
        ApiTestCase::assertStatusCode($response, 409);
        ApiTestCase::assertDetail($response, 'transfer_changed');
    });
});

/**
 * @return array<string, mixed>
 */
function transfersJson(ApiResponse $response): array
{
    if ($response->json === []) {
        Assert::fail(sprintf('Expected a JSON object body, got HTTP %d: %s', $response->status, substr($response->raw, 0, 80)));
    }

    return $response->json;
}

/**
 * @param array<string, mixed> $item
 * @param array<string, mixed> $extra
 *
 * @return array<string, mixed>
 */
function transfersPayload(array $item, array $extra = []): array
{
    return array_merge(['operation_id' => bin2hex(random_bytes(16)), 'expected' => $item], $extra);
}

/**
 * Item without its rev: transfers stamp the item in the list it lands in.
 *
 * @param array<string, mixed> $item
 *
 * @return array<string, mixed>
 */
function transfersBare(array $item): array
{
    return array_diff_key($item, ['rev' => true]);
}

/**
 * @param array<int, array<string, mixed>> $items
 *
 * @return array<int, array<string, mixed>>
 */
function transfersBareAll(array $items): array
{
    return array_values(array_map(transfersBare(...), $items));
}

/**
 * @return array<string, mixed>
 */
function transfersSnapshot(string $code): array
{
    return transfersJson(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));
}

/**
 * @param array<string, mixed> $snapshot
 *
 * @return array<int, array<string, mixed>>
 */
function transfersItemsOf(array $snapshot): array
{
    return transfersItemLists(transfersField($snapshot, 'items'));
}

/**
 * @return array<int, array<string, mixed>>
 */
function transfersItems(string $code): array
{
    return transfersItemsOf(transfersSnapshot($code));
}

/**
 * @param array<int, array<string, mixed>> $items
 *
 * @return array<string, mixed>
 */
function transfersNth(array $items, int $index): array
{
    return transfersItem($items[$index] ?? null);
}

/**
 * @return array<string, mixed>
 */
function transfersItem(mixed $item): array
{
    if (!is_array($item)) {
        Assert::fail(sprintf('Expected an item, got %s.', get_debug_type($item)));
    }
    $object = [];
    foreach ($item as $key => $value) {
        if (!is_string($key)) {
            Assert::fail(sprintf('Expected an item object with string keys, got a key of type %s.', get_debug_type($key)));
        }
        $object[$key] = $value;
    }

    return $object;
}

/**
 * @return array<int, array<string, mixed>>
 */
function transfersItemLists(mixed $value): array
{
    $items = [];
    foreach (transfersList($value) as $entry) {
        $items[] = transfersItem($entry);
    }

    return $items;
}

/**
 * @return array<int, mixed>
 */
function transfersList(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value)) {
        Assert::fail(sprintf('Expected a list, got %s.', get_debug_type($value)));
    }

    return $value;
}

/**
 * @param array<string, mixed> $object
 */
function transfersField(array $object, string $key): mixed
{
    if (!array_key_exists($key, $object)) {
        Assert::fail(sprintf('Expected the key "%s", got %s.', $key, implode(', ', array_keys($object))));
    }

    return $object[$key];
}

/**
 * @param array<int, array<string, mixed>> $items
 *
 * @return array<int, mixed>
 */
function transfersTexts(array $items): array
{
    return array_map(static fn (array $item): mixed => transfersField($item, 'text'), $items);
}

/**
 * @param array<string, mixed> $item
 */
function transfersId(array $item): int
{
    return transfersInt(transfersField($item, 'id'));
}

function transfersInt(mixed $value): int
{
    if (!is_int($value)) {
        Assert::fail(sprintf('Expected an int, got %s.', get_debug_type($value)));
    }

    return $value;
}

function transfersString(mixed $value): string
{
    if (!is_string($value)) {
        Assert::fail(sprintf('Expected a string, got %s.', get_debug_type($value)));
    }

    return $value;
}

/**
 * The first created item of a POST /items or POST /photos body.
 *
 * @param array<string, mixed> $body
 *
 * @return array<string, mixed>
 */
function transfersNewItem(array $body): array
{
    $created = transfersList(transfersField($body, 'created'));

    return transfersItem($created[0] ?? null);
}

/**
 * POST /items without a status check, like the Python tests that only read
 * the returned item.
 *
 * @param array<string, mixed> $fields
 *
 * @return array<string, mixed>
 */
function transfersAdd(string $code, array $fields): array
{
    return transfersJson(ApiTestCase::request('POST', '/items', ['json' => $fields, 'headers' => ApiTestCase::h($code)]));
}

/**
 * @param array<string, mixed> $fields
 */
function transfersPatch(string $code, int $itemId, array $fields): ApiResponse
{
    return ApiTestCase::request('PATCH', '/items/'.$itemId, ['json' => $fields, 'headers' => ApiTestCase::h($code)]);
}

/**
 * @param array<string, scalar|null> $query
 *
 * @return array<string, mixed>
 */
function transfersUpload(string $code, string $text, array $query = []): array
{
    return ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, array_merge(['text' => $text], $query));
}

function transfersPutThumb(string $code, int $photoId): ApiResponse
{
    return ApiTestCase::request('PUT', '/photos/'.$photoId.'/thumb', [
        'raw' => ApiTestCase::JPEG,
        'headers' => ['Content-Type' => 'image/jpeg', 'X-Wocheneinkauf-List' => $code],
    ]);
}

/**
 * @param array<string, mixed> $item
 *
 * @return array{id: int, name: string, thumb: bool}
 */
function transfersPhoto(array $item): array
{
    $photo = transfersField($item, 'photo');
    if (!is_array($photo)) {
        Assert::fail(sprintf('Expected a photo object, got %s.', get_debug_type($photo)));
    }
    $id = $photo['id'] ?? null;
    $name = $photo['name'] ?? null;
    $thumb = $photo['thumb'] ?? null;
    if (!is_int($id) || !is_string($name) || !is_bool($thumb)) {
        Assert::fail(sprintf('Expected a photo with an int id, a string name and a bool thumb, got %s.', json_encode($photo)));
    }

    return ['id' => $id, 'name' => $name, 'thumb' => $thumb];
}

/**
 * @param array<string, mixed> $item
 * @param array<string, mixed> $payload
 */
function transfersTransfer(string $source, string $target, array $item, array $payload): ApiResponse
{
    return ApiTestCase::request('POST', '/items/'.transfersId($item).'/transfer', ['json' => $payload, 'headers' => array_merge(ApiTestCase::h($source), ApiTestCase::target($target))]);
}

/**
 * @param array<string, mixed> $item
 * @param array<string, mixed> $payload
 */
function transfersUndo(string $source, string $target, array $item, array $payload): ApiResponse
{
    return ApiTestCase::request('POST', '/items/'.transfersId($item).'/transfer/undo', ['json' => ['operation_id' => transfersField($payload, 'operation_id')], 'headers' => array_merge(ApiTestCase::h($source), ApiTestCase::target($target))]);
}

/**
 * The moved item in the body of a transfer response.
 *
 * @return array<string, mixed>
 */
function transfersResultItem(ApiResponse $response): array
{
    return transfersItem(transfersField(transfersJson($response), 'item'));
}

/**
 * Food and Clothes with one item, as setup_item() in test_transfers.py.
 *
 * @return array{string, string, array<string, mixed>}
 */
function transfersSetupItem(string $text = 'Milch'): array
{
    $source = ApiTestCase::createList('Food');
    $target = ApiTestCase::createList('Clothes');

    return [$source, $target, transfersNewItem(transfersAdd($source, ['text' => $text, 'author' => 'Alex']))];
}

/**
 * Sends the transfer with exceptions passed through and returns what the app
 * threw. Fails when the app answered with a response.
 *
 * @param array<string, mixed> $item
 * @param array<string, mixed> $payload
 */
function transfersFailure(string $source, string $target, array $item, array $payload): Throwable
{
    $warnings = [];
    // A failed copy() warns before it returns false. The warnings are kept
    // out of the PHPUnit report here and shown when the app does not throw.
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        if ($level !== E_WARNING) {
            return false;
        }
        $warnings[] = $message;

        return true;
    }, E_WARNING);
    ApiTestCase::browser()->catchExceptions(false);
    $failure = null;
    try {
        transfersTransfer($source, $target, $item, $payload);
    } catch (Throwable $caught) {
        $failure = $caught;
    } finally {
        ApiTestCase::browser()->catchExceptions(true);
        restore_error_handler();
    }
    if ($failure === null) {
        Assert::fail(sprintf('Expected the transfer to throw, got a response. PHP warnings: %s', json_encode($warnings)));
    }

    return $failure;
}

/**
 * A service of the test container. A missing service fails the test.
 *
 * @template T of object
 *
 * @param class-string<T> $class
 *
 * @return T
 */
function transfersService(string $class): object
{
    $container = ApiTestCase::serviceContainer();
    if (!$container->has($class)) {
        Assert::fail(sprintf('The service %s is not registered.', $class));
    }
    $service = $container->get($class);
    if (!$service instanceof $class) {
        Assert::fail(sprintf('The service %s is not a %s.', $class, $class));
    }

    return $service;
}

/**
 * The frozen time of the app, as int(time.time()) in the Python tests.
 */
function transfersNow(): int
{
    return ApiTestCase::mockTime()->now()->getTimestamp();
}

/**
 * The paths glob() finds. A failed glob() fails the test.
 *
 * @return array<int, string>
 */
function transfersGlob(string $pattern): array
{
    $paths = glob($pattern);
    if ($paths === false) {
        Assert::fail(sprintf('glob() failed for %s.', $pattern));
    }

    return $paths;
}

function transfersImagesDir(): string
{
    return transfersString($_ENV['WOCHENEINKAUF_IMAGES'] ?? null);
}
