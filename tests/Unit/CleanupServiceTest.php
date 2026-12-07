<?php

declare(strict_types=1);

use App\Cleanup\CleanupTerminateListener;
use App\Cleanup\CleanupService;
use App\Photo\PhotoStorage;
use App\Store\Store;
use App\Tests\ApiTestCase;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPUnit\Framework\Assert;
use Monolog\Handler\TestHandler;
use Monolog\Level;

/*
 * Ports of the cleanup rows of tests/test_store.py and of the loop test of
 * tests/test_cleanup.py (wocheneinkauf-api-docker):
 *
 * - test_delete_orphaned_photos (test_store.py:444)
 * - test_remove_photo_files (test_store.py:487)
 * - test_delete_expired_rules (test_store.py:535)
 * - test_delete_expired_rechecks_inside_transaction (test_store.py:572)
 * - test_remove_list_dirs (test_store.py:580)
 * - test_loop_runs_at_start_repeats_and_survives_errors (test_cleanup.py:58)
 *
 * `App\Store\Store` follows the Python method names in camelCase (the contract of
 * tests/Store/ListsItemsStoreTest.php applies: createList(), touch(), revision(),
 * addItems(), updateItem()):
 *
 * - delete_expired(now, empty_days, idle_days) -> deleteExpired(): list<int>, sorted ids
 * - delete_orphaned_photos(before) -> deleteOrphanedPhotos(): list<array{int, string}>,
 *   each entry [list id, photo name], sorted
 *
 * `App\Photo\PhotoStorage` (plan: "paths, streaming JPEG read, thumb placement,
 * file/dir removal"):
 *
 * - image_path(list_id, name) -> imagePath(int $listId, string $name): string
 * - thumb_path(list_id, name) -> thumbPath(int $listId, string $name): string
 * - remove_list_dirs(ids) -> removeListDirs(list<int> $ids): void
 * - remove_photo_files(photos) -> removePhotoFiles(list<array{int, string}> $photos): void
 *
 * Python `cleanup.loop()` (test_cleanup.py:58) runs `run_once` at start, then every
 * CLEANUP_INTERVAL_MINUTES, and keeps running after an error. The PHP port is
 * `App\Cleanup\CleanupTerminateListener` (kernel.terminate), which runs the cleanup
 * only when enough time passed since the last run of any worker process (the
 * last run is kept in the database, see tests/Api/CleanupCadenceTest.php).
 * That gating is the pure static function
 *
 *   CleanupTerminateListener::isDue(?int $lastRun, int $now, int $intervalSeconds): bool
 *
 * (no run yet = due; due when now - lastRun >= interval). A failed run also counts as
 * the last run, exactly like the Python loop sleeps after an exception.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class CleanupServiceTestHelpers
{
    public const NOW = 1_800_000_000;
    public const DAY = 86_400;
    public const IMG_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg';
    public const IMG_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg';
    public const THUMB = "\xff\xd8\xff\xdb";

    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    /**
     * A service of the test container. The lookup goes through a callable: the Symfony
     * rules of PHPStan would otherwise require the service in the compiled container,
     * which does not have it while the implementation is missing.
     */
    private static function service(string $class): object
    {
        $get = ApiTestCase::serviceContainer()->get(...);
        $service = $get($class);
        if (!\is_object($service)) {
            Assert::fail(sprintf('Expected the service %s in the test container', $class));
        }

        return $service;
    }

    /** The App\Store\Store service of the test container. */
    public static function store(): Store
    {
        if (!class_exists(Store::class)) {
            Assert::fail('The class '.Store::class.' does not exist yet');
        }

        $store = self::service(Store::class);
        if (!$store instanceof Store) {
            Assert::fail('Expected the service '.Store::class.' in the test container');
        }

        return $store;
    }

    /** The App\Photo\PhotoStorage service of the test container. */
    public static function photoStorage(): PhotoStorage
    {
        if (!class_exists(PhotoStorage::class)) {
            Assert::fail('The class '.PhotoStorage::class.' does not exist yet');
        }

        $storage = self::service(PhotoStorage::class);
        if (!$storage instanceof PhotoStorage) {
            Assert::fail('Expected the service '.PhotoStorage::class.' in the test container');
        }

        return $storage;
    }

    /** The AppCleanupCleanupService service of the test container. */
    /** Monolog's main handler of the test container: a TestHandler in the test environment. */
    public static function logHandler(): TestHandler
    {
        $handler = self::service('monolog.handler.main');
        if (!$handler instanceof TestHandler) {
            Assert::fail(sprintf('monolog.handler.main is %s, expected %s (config/packages/monolog.yaml, when@test).', get_debug_type($handler), TestHandler::class));
        }

        return $handler;
    }

    public static function cleanupService(): CleanupService
    {
        if (!class_exists(CleanupService::class)) {
            Assert::fail('The class '.CleanupService::class.' does not exist yet');
        }

        $service = self::service(CleanupService::class);
        if (!$service instanceof CleanupService) {
            Assert::fail('Expected the service '.CleanupService::class.' in the test container');
        }

        return $service;
    }

    /** `new_list()` of test_store.py: a list created at `now`, by id. */
    public static function newList(Store $store, int $now = self::NOW): int
    {
        $code = '';
        for ($i = 0; $i < 26; ++$i) {
            $code .= self::ALPHABET[random_int(0, 31)];
        }

        return $store->createList(hash('sha256', $code), 'Test', $now);
    }

    /**
     * `setup()` of test_delete_expired_rules (test_store.py:535): five lists at the
     * ages the rules need.
     *
     * @return array{int, int, int, int, int} [empty_old, empty_new, full_old, full_mid, done_only]
     */
    public static function seedRuleLists(Store $store): array
    {
        $now = self::NOW;
        $emptyOld = self::newList($store, $now - 31 * self::DAY);
        $emptyNew = self::newList($store, $now - 29 * self::DAY);
        $fullOld = self::newList($store, $now - 91 * self::DAY);
        $fullMid = self::newList($store, $now - 60 * self::DAY);
        $doneOnly = self::newList($store, $now - 60 * self::DAY);

        $store->addItems($fullOld, [['A', null]], null, $now);
        $store->addItems($fullMid, [['A', null]], null, $now);
        [[$done]] = $store->addItems($doneOnly, [['A', null]], null, $now);
        $store->updateItem($doneOnly, self::itemId($done), null, true);

        return [$emptyOld, $emptyNew, $fullOld, $fullMid, $doneOnly];
    }

    /** An integer as DBAL or JSON delivers it. */
    public static function toInt(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && \ctype_digit($value)) {
            return (int) $value;
        }

        Assert::fail(sprintf('Expected an integer, got %s', get_debug_type($value)));
    }

    /** `codes.normalize()`: lower case, without whitespace and dashes, o, i and l as digits. */
    public static function normalizeCode(string $code): string
    {
        $plain = preg_replace('/[\s-]+/', '', strtolower($code)) ?? '';

        return strtr($plain, ['o' => '0', 'i' => '1', 'l' => '1']);
    }

    /** The id of the list behind a code: the row with the sha256 of the normalized code. */
    public static function listId(string $code): int
    {
        $id = ApiTestCase::secondConnection()->fetchOne(
            'SELECT id FROM lists WHERE key_hash = ?',
            [hash('sha256', self::normalizeCode($code))],
        );
        if ($id === false) {
            Assert::fail(sprintf('No list behind the code %s', $code));
        }

        return self::toInt($id);
    }

    /**
     * The n-th created item of an upload or add response.
     *
     * @param array<mixed, mixed> $body
     *
     * @return array<mixed, mixed>
     */
    public static function created(array $body, int $index): array
    {
        $created = $body['created'] ?? null;
        if (!\is_array($created)) {
            Assert::fail(sprintf('Expected created to be a list, got %s', get_debug_type($created)));
        }

        $item = $created[$index] ?? null;
        if (!\is_array($item)) {
            Assert::fail(sprintf('Expected created[%d] to be an item, got %s', $index, get_debug_type($item)));
        }

        return $item;
    }

    /** @param array<mixed, mixed> $item */
    public static function itemId(array $item): int
    {
        $id = $item['id'] ?? null;
        if (!\is_int($id)) {
            Assert::fail('Expected the item to carry an id');
        }

        return $id;
    }

    /**
     * `item["photo"]`: id and name of the photo of an uploaded item.
     *
     * @param array<mixed, mixed> $item
     *
     * @return array{id: int, name: string}
     */
    public static function photo(array $item): array
    {
        $photo = $item['photo'] ?? null;
        if (!\is_array($photo)) {
            Assert::fail('Expected the item to have a photo, got '.get_debug_type($photo));
        }

        $id = $photo['id'] ?? null;
        ApiTestCase::assertIsInt($id);
        $name = $photo['name'] ?? null;
        ApiTestCase::assertIsString($name);

        return ['id' => $id, 'name' => $name];
    }

    /** @return list<string> */
    public static function photoNames(int $listId): array
    {
        $names = [];
        foreach (ApiTestCase::secondConnection()->fetchFirstColumn('SELECT name FROM photos WHERE list_id = ? ORDER BY id', [$listId]) as $name) {
            if (!\is_string($name)) {
                Assert::fail(sprintf('Expected a photo name, got %s', get_debug_type($name)));
            }
            $names[] = $name;
        }

        return $names;
    }

    public static function itemCount(): int
    {
        return self::toInt(ApiTestCase::secondConnection()->fetchOne('SELECT COUNT(*) FROM items'));
    }

    public static function write(string $path, string $bytes): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, $bytes);
    }
}

describe('test_store.py', function (): void {
    it('test_delete_orphaned_photos — only photos orphaned before the cutoff go, without a revision bump', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $code = ApiTestCase::createList();

        $item = CleanupServiceTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => '']), 0);
        $photo = CleanupServiceTestHelpers::photo($item);
        ApiTestCase::assertStatusCode(
            ApiTestCase::request('PUT', '/photos/'.$photo['id'].'/thumb', [
                'headers' => ApiTestCase::h($code),
                'raw' => CleanupServiceTestHelpers::THUMB,
            ]),
            200,
        );
        $kept = CleanupServiceTestHelpers::photo(
            CleanupServiceTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => '']), 0),
        );
        ApiTestCase::assertStatusCode(
            ApiTestCase::request('DELETE', '/items/'.CleanupServiceTestHelpers::itemId($item), ['headers' => ApiTestCase::h($code)]),
            200,
        );

        $connection = ApiTestCase::secondConnection();
        $listId = CleanupServiceTestHelpers::listId($code);
        $orphanedAt = CleanupServiceTestHelpers::toInt($connection->fetchOne('SELECT orphaned_at FROM photos WHERE id = ?', [$photo['id']]));

        $store = CleanupServiceTestHelpers::store();
        $rev = $store->revision($listId);

        expect($store->deleteOrphanedPhotos($orphanedAt))->toBe([])
            ->and($store->deleteOrphanedPhotos($orphanedAt + 1))->toBe([[$listId, $photo['name']]])
            ->and(CleanupServiceTestHelpers::photoNames($listId))->toBe([$kept['name']])
            // invisible to clients: no revision bump
            ->and($store->revision($listId))->toBe($rev);
    });

    it('test_remove_photo_files — removes the image and the thumb of the given photos, ignoring missing files and bad names', function (): void {
        ApiTestCase::bootTestKernel();
        $storage = CleanupServiceTestHelpers::photoStorage();
        $lid = CleanupServiceTestHelpers::newList(CleanupServiceTestHelpers::store());

        $path = $storage->imagePath($lid, CleanupServiceTestHelpers::IMG_A);
        $thumb = $storage->thumbPath($lid, CleanupServiceTestHelpers::IMG_A);
        CleanupServiceTestHelpers::write($path, "\xff\xd8\xff");
        CleanupServiceTestHelpers::write($thumb, "\xff\xd8\xff");

        $storage->removePhotoFiles([
            [$lid, CleanupServiceTestHelpers::IMG_A],
            [$lid, CleanupServiceTestHelpers::IMG_B],
            [$lid, '../../etc/passwd'],
        ]);

        expect(file_exists($path))->toBeFalse()
            ->and(file_exists($thumb))->toBeFalse();
    });

    it('test_delete_expired_rules — empty lists go by the empty rule, lists with items by the idle rule, 0 disables a rule', function (): void {
        ApiTestCase::bootTestKernel();
        $store = CleanupServiceTestHelpers::store();
        $now = CleanupServiceTestHelpers::NOW;

        [$emptyOld, $emptyNew, $fullOld, $fullMid, $doneOnly] = CleanupServiceTestHelpers::seedRuleLists($store);

        // 0 disables a rule
        expect($store->deleteExpired($now, 0, 0))->toBe([])
            ->and($store->deleteExpired($now, 0, 90))->toBe([$fullOld])
            ->and($store->deleteExpired($now, 30, 0))->toBe([$emptyOld])
            // done items count as items: done_only only expires via the idle rule
            ->and($store->deleteExpired($now, 1, 0))->toBe([$emptyNew])
            ->and($store->deleteExpired($now, 0, 59))->toBe([$fullMid, $doneOnly])
            ->and($store->deleteExpired($now, 1, 1))->toBe([]);

        // the same five lists again
        [$emptyOld, $emptyNew, $fullOld, $fullMid, $doneOnly] = CleanupServiceTestHelpers::seedRuleLists($store);
        expect($store->deleteExpired($now, 30, 90))->toBe([$emptyOld, $fullOld]);
        foreach ([$emptyOld, $fullOld] as $gone) {
            expect($store->revision($gone))->toBeNull();
        }

        foreach ([$emptyNew, $fullMid, $doneOnly] as $kept) {
            expect($store->revision($kept))->not->toBeNull();
        }

        // items went with the lists (cascade)
        expect(CleanupServiceTestHelpers::itemCount())->toBe(2);
    });

    it('test_delete_expired_rechecks_inside_transaction — an access right before the delete keeps the list', function (): void {
        ApiTestCase::bootTestKernel();
        $store = CleanupServiceTestHelpers::store();
        $now = CleanupServiceTestHelpers::NOW;

        $lid = CleanupServiceTestHelpers::newList($store, $now - 31 * CleanupServiceTestHelpers::DAY);
        $store->touch($lid, $now);

        // the rules are evaluated by the DELETE itself, not by an earlier SELECT
        expect($store->deleteExpired($now, 30, 90))->toBe([]);
    });

    it('test_remove_list_dirs — removes the image directories of the given lists, a missing directory is no error', function (): void {
        ApiTestCase::bootTestKernel();
        $storage = CleanupServiceTestHelpers::photoStorage();
        $store = CleanupServiceTestHelpers::store();

        $a = CleanupServiceTestHelpers::newList($store);
        $b = CleanupServiceTestHelpers::newList($store);
        $pa = $storage->imagePath($a, CleanupServiceTestHelpers::IMG_A);
        $pb = $storage->imagePath($b, CleanupServiceTestHelpers::IMG_B);
        CleanupServiceTestHelpers::write($pa, 'x');
        CleanupServiceTestHelpers::write($pb, 'x');

        $storage->removeListDirs([$a, 999]); // missing dir: no error

        expect(is_dir(\dirname($pa)))->toBeFalse()
            ->and(file_exists($pb))->toBeTrue();
    });
});

describe('test_cleanup.py', function (): void {
    it('test_loop_runs_at_start_repeats_and_survives_errors — the cleanup runs at start, then every interval, whatever the last run did', function (): void {
        if (!class_exists(CleanupTerminateListener::class)) {
            Assert::fail('The class '.CleanupTerminateListener::class.' does not exist yet');
        }

        $now = CleanupServiceTestHelpers::NOW;
        $interval = 60; // CLEANUP_INTERVAL_MINUTES

        // no run yet: due at start
        expect(CleanupTerminateListener::isDue(null, $now, $interval))->toBeTrue()
            // not due before the interval passed, even after a failed run
            ->and(CleanupTerminateListener::isDue($now, $now + $interval - 1, $interval))->toBeFalse()
            // due again once the interval passed
            ->and(CleanupTerminateListener::isDue($now, $now + $interval, $interval))->toBeTrue()
            ->and(CleanupTerminateListener::isDue($now, $now + 5 * $interval, $interval))->toBeTrue();
    });

    it('test_loop_runs_at_start_repeats_and_survives_errors — a failing cleanup logs "cleanup failed" and does not throw', function (): void {
        $service = CleanupServiceTestHelpers::cleanupService();
        $connection = ApiTestCase::secondConnection();

        // The store cannot delete: the items table is gone (the "disk on fire" of the Python test).
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $connection->executeStatement('DROP TABLE items');
        try {
            $service->runOnce(CleanupServiceTestHelpers::NOW);
        } finally {
            ApiTestCase::applySchema();
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        expect(CleanupServiceTestHelpers::logHandler()->hasRecordThatContains('cleanup failed', Level::Error))->toBeTrue();
    });
});
