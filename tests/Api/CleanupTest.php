<?php

declare(strict_types=1);

use App\Cleanup\CleanupService;
use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\DatePoint;

/*
 * Ports of the cleanup tests of the Python suite (wocheneinkauf-api-docker):
 *
 * test_cleanup.py:
 * - test_run_once_deletes_rows_dirs_and_wakes_waiters (test_cleanup.py:20)
 * - test_rules_follow_settings (test_cleanup.py:47)
 * - test_run_once_deletes_orphaned_photos_after_the_grace_time (test_cleanup.py:86)
 * (test_cleanup.py:58, the loop, is a unit test of the interval gating in
 * tests/Unit/CleanupServiceTest.php.)
 *
 * test_api.py:
 * - test_clear_done_orphans_and_cleanup_removes_files (test_api.py:459)
 *
 * Python `cleanup.run_once(store, notifier, settings, now)` -> `App\Cleanup\CleanupService::runOnce(int $now): int`
 * (plan decision 10), taken from the test container. The terminate listener that
 * calls it never fires in the browser, so the tests call runOnce() themselves;
 * tests/Api/CleanupCadenceTest.php runs the listener by hand.
 *
 * "docs/01-spec.md" (section "Cleanup") has no Python twin: runOnce() also removes
 * expired bundles and transfer receipts older than an hour.
 *
 * Expected state: red, because the routes do not exist yet.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class CleanupTestHelpers
{
    public const DAY = 86_400;
    public const THUMB = "\xff\xd8\xff\xdb";

    /** Freezes the app clock at an epoch second. */
    public static function mockTimeAt(int $timestamp): void
    {
        ApiTestCase::mockTime(new DatePoint(sprintf('@%d', $timestamp)));
    }

    /** Seconds of the (mocked) clock the app uses. */
    public static function now(): int
    {
        return Clock::get()->now()->getTimestamp();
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

    /**
     * `item["photo"]`: id and name.
     *
     * @param array<mixed, mixed> $item
     *
     * @return array{id: int, name: string}
     */
    public static function photo(array $item): array
    {
        $photo = $item['photo'] ?? null;
        if (!\is_array($photo)) {
            Assert::fail('Expected the item to carry a photo');
        }

        $id = $photo['id'] ?? null;
        $name = $photo['name'] ?? null;
        if (!\is_int($id) || !\is_string($name)) {
            Assert::fail('Expected the item to carry a photo with id and name');
        }

        return ['id' => $id, 'name' => $name];
    }

    /** Moves the last access of a list, addressed by its unique name. */
    public static function age(string $name, int $lastAccessAt): void
    {
        $updated = ApiTestCase::secondConnection()->executeStatement(
            'UPDATE lists SET last_access_at = ? WHERE name = ?',
            [$lastAccessAt, $name],
        );
        Assert::assertSame(1, $updated, sprintf('Expected one list named %s', $name));
    }

    public static function listId(string $name): int
    {
        return self::toInt(ApiTestCase::secondConnection()->fetchOne('SELECT id FROM lists WHERE name = ?', [$name]));
    }

    /** The revision of a list, or null when the list is gone. */
    public static function revision(string $name): ?int
    {
        $revision = ApiTestCase::secondConnection()->fetchOne('SELECT revision FROM lists WHERE name = ?', [$name]);

        return \is_int($revision) ? $revision : null;
    }

    public static function imagesDir(): string
    {
        $dir = $_ENV['WOCHENEINKAUF_IMAGES'] ?? null;
        ApiTestCase::assertIsString($dir, 'The test harness sets WOCHENEINKAUF_IMAGES');

        return $dir;
    }

    public static function imagePath(int $listId, string $name): string
    {
        return self::imagesDir().'/'.$listId.'/'.$name;
    }

    public static function thumbPath(int $listId, string $name): string
    {
        return \dirname(self::imagePath($listId, $name)).'/'.pathinfo($name, \PATHINFO_FILENAME).'.thumb.jpg';
    }

    /** THUMB of test_api.py: the bytes the API tests upload as a thumbnail. */
    public static function apiThumb(): string
    {
        return self::THUMB.str_repeat("\x01", 50);
    }

    /**
     * The photos of a GET /list response.
     *
     * @return array<int, array<array-key, mixed>>
     */
    public static function photos(mixed $photos): array
    {
        if (!\is_array($photos)) {
            Assert::fail(sprintf('Expected photos to be a list, got %s', get_debug_type($photos)));
        }

        $list = [];
        foreach ($photos as $photo) {
            if (!\is_array($photo)) {
                Assert::fail(sprintf('Expected every photo to be an object, got %s', get_debug_type($photo)));
            }

            $list[] = $photo;
        }

        return $list;
    }

    /** The App\Cleanup\CleanupService of the test container. */
    public static function cleanupService(): CleanupService
    {
        if (!class_exists(CleanupService::class)) {
            Assert::fail('The class '.CleanupService::class.' does not exist yet');
        }

        $container = ApiTestCase::serviceContainer();
        if (!$container->has(CleanupService::class)) {
            Assert::fail('The service '.CleanupService::class.' is not registered');
        }

        $service = $container->get(CleanupService::class);
        if (!$service instanceof CleanupService) {
            Assert::fail('Expected the service '.CleanupService::class.' in the test container');
        }

        return $service;
    }

    /** The service built from the current environment: a new kernel re-reads the variables. */
    public static function cleanupServiceBooted(): CleanupService
    {
        ApiTestCase::bootTestKernel();

        return self::cleanupService();
    }

    /** A bundle of two lists; returns the token. */
    public static function makeBundle(string $a, string $b): string
    {
        $response = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]);
        ApiTestCase::assertStatusCode($response, 201);

        return self::token($response);
    }

    /** The token of a POST /bundles response. */
    public static function token(ApiResponse $response): string
    {
        $token = $response->json['token'] ?? null;
        ApiTestCase::assertIsString($token);

        return $token;
    }

    /** An integer as DBAL delivers it. */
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
}

describe('test_cleanup.py', function (): void {
    it('test_run_once_deletes_rows_dirs_and_wakes_waiters — cleanup removes old lists with their files, keeps recent ones and ends polls on removed lists', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '1']);
        CleanupTestHelpers::mockTimeAt(1_800_000_000);
        $now = CleanupTestHelpers::now();
        $old = ApiTestCase::createList('Old');
        ApiTestCase::createList('Kept');
        $idle = ApiTestCase::createList('Idle');

        // an idle list has items; the remembered photo has a file on disk
        ApiTestCase::addItem('Milch', $idle);
        $photo = CleanupTestHelpers::photo(CleanupTestHelpers::created(
            ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $idle, ['text' => 'Brot', 'persist' => 'true']),
            0,
        ));
        CleanupTestHelpers::age('Old', $now - 31 * CleanupTestHelpers::DAY);
        CleanupTestHelpers::age('Kept', $now - 29 * CleanupTestHelpers::DAY);
        CleanupTestHelpers::age('Idle', $now - 91 * CleanupTestHelpers::DAY);
        $idleId = CleanupTestHelpers::listId('Idle');

        Assert::assertFileExists(CleanupTestHelpers::imagePath($idleId, $photo['name']));

        $cleanup = CleanupTestHelpers::cleanupService();
        expect($cleanup->runOnce($now))->toBe(2);

        // the waiter on the old list gets no revision any more
        $poll = ApiTestCase::request('GET', '/events', ['query' => ['since' => 0], 'headers' => ApiTestCase::h($old)]);
        ApiTestCase::assertStatusCode($poll, 404);
        expect($poll->json)->toBe(['detail' => 'list_not_found']);

        expect(CleanupTestHelpers::revision('Old'))->toBeNull()
            ->and(CleanupTestHelpers::revision('Idle'))->toBeNull()
            ->and(CleanupTestHelpers::revision('Kept'))->toBe(0);

        Assert::assertDirectoryDoesNotExist(CleanupTestHelpers::imagesDir().'/'.$idleId);

        expect($cleanup->runOnce($now))->toBe(0);
    });

    it('test_rules_follow_settings — the empty-list rule follows CLEANUP_EMPTY_DAYS', function (): void {
        CleanupTestHelpers::mockTimeAt(1_800_000_000);
        $now = CleanupTestHelpers::now();
        ApiTestCase::createList('Old');
        CleanupTestHelpers::age('Old', $now - 31 * CleanupTestHelpers::DAY);

        ApiTestCase::withEnv(['WOCHENEINKAUF_CLEANUP_EMPTY_DAYS' => '0']);
        expect(CleanupTestHelpers::cleanupServiceBooted()->runOnce($now))->toBe(0)
            ->and(CleanupTestHelpers::revision('Old'))->toBe(0);

        ApiTestCase::withEnv(['WOCHENEINKAUF_CLEANUP_EMPTY_DAYS' => '40']);
        expect(CleanupTestHelpers::cleanupServiceBooted()->runOnce($now))->toBe(0)
            ->and(CleanupTestHelpers::revision('Old'))->toBe(0);

        // the default of docs/01-spec.md: 30 days
        ApiTestCase::withEnv(['WOCHENEINKAUF_CLEANUP_EMPTY_DAYS' => '30']);
        expect(CleanupTestHelpers::cleanupServiceBooted()->runOnce($now))->toBe(1)
            ->and(CleanupTestHelpers::revision('Old'))->toBeNull();
    });

    it('test_run_once_deletes_orphaned_photos_after_the_grace_time — a photo of a deleted item goes after the grace time, a remembered one stays', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_PHOTO_GRACE_MINUTES' => '10']);
        $now = 1_800_000_000;
        CleanupTestHelpers::mockTimeAt($now - 700);
        $code = ApiTestCase::createList();

        $old = CleanupTestHelpers::photo(CleanupTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        $fresh = CleanupTestHelpers::photo(CleanupTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        $remembered = CleanupTestHelpers::photo(CleanupTestHelpers::created(
            ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Brot', 'persist' => 'true']),
            0,
        ));
        foreach ([$old, $fresh, $remembered] as $photo) {
            ApiTestCase::assertStatusCode(
                ApiTestCase::request('PUT', '/photos/'.$photo['id'].'/thumb', ['headers' => ApiTestCase::h($code), 'raw' => CleanupTestHelpers::THUMB]),
                200,
            );
        }
        $listId = CleanupTestHelpers::listId('Familie');

        CleanupTestHelpers::mockTimeAt($now - 601);
        ApiTestCase::assertStatusCode(ApiTestCase::request('DELETE', '/items/'.$old['id'], ['headers' => ApiTestCase::h($code)]), 200);
        CleanupTestHelpers::mockTimeAt($now - 599);
        ApiTestCase::assertStatusCode(ApiTestCase::request('DELETE', '/items/'.$fresh['id'], ['headers' => ApiTestCase::h($code)]), 200);

        $list = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($list, 200);
        $rev = $list->json['revision'] ?? null;
        ApiTestCase::assertIsInt($rev);

        CleanupTestHelpers::mockTimeAt($now);
        $cleanup = CleanupTestHelpers::cleanupService();
        expect($cleanup->runOnce($now))->toBe(0);

        // orphaned 601 s ago, grace 600 s: gone with the thumbnail
        Assert::assertFileDoesNotExist(CleanupTestHelpers::imagePath($listId, $old['name']));
        Assert::assertFileDoesNotExist(CleanupTestHelpers::thumbPath($listId, $old['name']));
        // orphaned 599 s ago and remembered: kept
        Assert::assertFileExists(CleanupTestHelpers::imagePath($listId, $fresh['name']));
        Assert::assertFileExists(CleanupTestHelpers::imagePath($listId, $remembered['name']));

        $gone = ApiTestCase::request('GET', '/images/'.$old['name'], ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($gone, 404);
        expect($gone->json)->toBe(['detail' => 'image not found']);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/images/'.$fresh['name'], ['headers' => ApiTestCase::h($code)]), 200);

        // deleting files does not change the list
        expect(CleanupTestHelpers::revision('Familie'))->toBe($rev);
        // without grace the fresh one goes too; the remembered one stays
        ApiTestCase::withEnv(['WOCHENEINKAUF_PHOTO_GRACE_MINUTES' => '0']);
        CleanupTestHelpers::cleanupServiceBooted()->runOnce($now);
        Assert::assertFileDoesNotExist(CleanupTestHelpers::imagePath($listId, $fresh['name']));
        Assert::assertFileExists(CleanupTestHelpers::imagePath($listId, $remembered['name']));
    });
});

describe('docs/01-spec.md cleanup', function (): void {
    it('run_once — removes expired bundles and transfer receipts older than an hour, keeps the others', function (): void {
        CleanupTestHelpers::mockTimeAt(1_800_000_000);
        $now = CleanupTestHelpers::now();
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        $fresh = CleanupTestHelpers::makeBundle($a, $b);
        $expired = CleanupTestHelpers::makeBundle($a, $b);
        $connection = ApiTestCase::secondConnection();
        // list ids restart at 1 before every test: the second bundle is the expired one
        $connection->executeStatement('UPDATE bundles SET expires_at = 1 WHERE id = (SELECT MAX(id) FROM bundles)');

        $source = CleanupTestHelpers::listId('A');
        $target = CleanupTestHelpers::listId('B');
        foreach (['00000000-0000-4000-8000-000000000001' => $now - 3601, '00000000-0000-4000-8000-000000000002' => $now - 3599] as $operation => $createdAt) {
            $connection->executeStatement(
                'INSERT INTO item_transfers (operation_id, source_id, target_id, item_id, request_json, original_json, result_json, photo_state_json, created_at)
                 VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?)',
                [$operation, $source, $target, '{}', '{}', '{}', '{}', $createdAt],
            );
        }

        CleanupTestHelpers::cleanupService()->runOnce($now);

        expect(CleanupTestHelpers::toInt($connection->fetchOne('SELECT COUNT(*) FROM item_transfers')))->toBe(1)
            ->and(CleanupTestHelpers::toInt($connection->fetchOne('SELECT COUNT(*) FROM bundles')))->toBe(1);

        $gone = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($expired)]);
        ApiTestCase::assertStatusCode($gone, 404);
        expect($gone->json)->toBe(['detail' => 'bundle_not_found']);
        $kept = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($fresh)]);
        ApiTestCase::assertStatusCode($kept, 200);
    });
});

describe('test_api.py', function (): void {
    it('test_clear_done_orphans_and_cleanup_removes_files — clearing the done items orphans their photos, and cleanup removes the files after the grace time', function (): void {
        CleanupTestHelpers::mockTimeAt(1_800_000_000);
        $now = CleanupTestHelpers::now();
        $code = ApiTestCase::createList();
        $looseItem = CleanupTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0);
        $keptItem = CleanupTestHelpers::created(
            ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Brot', 'persist' => 'true']),
            0,
        );
        $loose = CleanupTestHelpers::photo($looseItem);
        $kept = CleanupTestHelpers::photo($keptItem);

        ApiTestCase::request('PUT', '/photos/'.$loose['id'].'/thumb', ['headers' => ApiTestCase::h($code), 'raw' => CleanupTestHelpers::apiThumb()]);
        foreach ([$looseItem, $keptItem] as $item) {
            ApiTestCase::request('PATCH', '/items/'.CleanupTestHelpers::toInt($item['id'] ?? null), ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        }

        $cleared = ApiTestCase::request('DELETE', '/items', ['query' => ['done' => 'true'], 'headers' => ApiTestCase::h($code)]);
        expect($cleared->json['removed'] ?? null)->toBe(2);

        $listId = CleanupTestHelpers::listId('Familie');
        $full = CleanupTestHelpers::imagePath($listId, $loose['name']);
        $thumb = CleanupTestHelpers::thumbPath($listId, $loose['name']);
        Assert::assertFileExists($full);
        Assert::assertFileExists($thumb);

        $cleanup = CleanupTestHelpers::cleanupService();
        // the default grace time is 60 minutes
        $cleanup->runOnce($now + 59 * 60);
        Assert::assertFileExists($full);

        $cleanup->runOnce($now + 61 * 60);
        Assert::assertFileDoesNotExist($full);
        Assert::assertFileDoesNotExist($thumb);

        // remembered photo stays in the library without items
        $list = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        expect($list->json['items'] ?? null)->toBe([])
            ->and(array_column(CleanupTestHelpers::photos($list->json['photos'] ?? null), 'label'))->toBe(['🍞 Brot']);
        Assert::assertFileExists(CleanupTestHelpers::imagePath($listId, $kept['name']));
    });
});
