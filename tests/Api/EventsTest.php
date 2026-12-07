<?php

declare(strict_types=1);

use App\Cleanup\CleanupService;
use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\Clock;

/*
 * Ports of the long-poll tests of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_photo_changes_wake_long_polls (test_api.py:570)
 * - test_events_immediate_wake_and_timeout (test_api.py:592)
 * - test_events_404_when_list_removed_by_cleanup (test_api.py:617)
 *
 * Real concurrency is out of scope (plan: a Phase 4 smoke test). The browser request
 * is synchronous, so a Python "poll started before the write, then the write wakes it"
 * is "poll since the revision before the write, after the write": the poll must return
 * the next revision at once, long before the long-poll timeout. The timeout path runs
 * with WOCHENEINKAUF_LONG_POLL_SECONDS=1 (the Python test uses 0.2 s) and the clock is
 * is real, because the poller sleeps for real.
 *
 * PHP only, no pytest twin: the caps on long polls that wait at once
 * (App\Events\EventSlots). A cap is tested with its lock held from a second
 * database connection, as the browser request is synchronous.
 *
 * Python `cleanup.run_once(store, notifier, settings, now)` -> `App\Cleanup\CleanupService::runOnce(int $now): int`
 * (plan decision 10), taken from the test container.
 */

final class EventsTestHelpers
{
    public const DAY = 86_400;
    public const THUMB = "\xff\xd8\xff\xdb";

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
     * `item["photo"]["id"]`.
     *
     * @param array<mixed, mixed> $item
     */
    public static function photoId(array $item): int
    {
        $photo = $item['photo'] ?? null;
        if (!\is_array($photo)) {
            Assert::fail('Expected the item to carry a photo');
        }

        $id = $photo['id'] ?? null;
        ApiTestCase::assertIsInt($id);

        return $id;
    }

    /** The `revision` of a GET /list body. */
    public static function revision(ApiResponse $response): int
    {
        $revision = $response->json['revision'] ?? null;
        ApiTestCase::assertIsInt($revision);

        return $revision;
    }

    /** Seconds of the (mocked) clock the app uses. */
    public static function now(): int
    {
        return Clock::get()->now()->getTimestamp();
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

    /** GET /events?since=… of a list. */
    public static function poll(string $code, int $since): ApiResponse
    {
        return ApiTestCase::request('GET', '/events', ['query' => ['since' => $since], 'headers' => ApiTestCase::h($code)]);
    }

    /**
     * A fresh list with one item, so that a poll since 0 returns at once. The
     * list gets an id that no other test database uses: the lock names of the
     * long poll caps are server-wide in MariaDB.
     *
     * @return array{code: string, id: int}
     */
    public static function pollableList(): array
    {
        $code = ApiTestCase::createList();

        $other = ApiTestCase::secondConnection();
        $id = $other->fetchOne('SELECT MAX(id) FROM lists');
        ApiTestCase::assertIsInt($id);
        // Before the item: items reference the id of their list.
        $other->executeStatement('UPDATE lists SET id = id + 2000000000 WHERE id = ?', [$id]);

        ApiTestCase::addItem('Milch', $code);

        return ['code' => $code, 'id' => $id + 2000000000];
    }

    /**
     * Holds the named lock from a second database connection while $while runs.
     *
     * @template T
     *
     * @param \Closure(): T $while
     *
     * @return T
     */
    public static function holding(string $name, \Closure $while): mixed
    {
        $other = ApiTestCase::secondConnection();
        Assert::assertSame(1, $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $name]), "Expected the lock $name to be free");

        try {
            return $while();
        } finally {
            $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
        }
    }
}

describe('test_api.py', function (): void {
    it('test_photo_changes_wake_long_polls — every photo change returns the next revision to a poll since the previous one', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '3']);
        $code = ApiTestCase::createList();
        $item = EventsTestHelpers::created(
            ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Brot', 'persist' => 'true']),
            0,
        );
        $pid = EventsTestHelpers::photoId($item);

        $changes = [
            ['PUT', '/photos/'.$pid.'/thumb', ['headers' => ApiTestCase::h($code), 'raw' => EventsTestHelpers::THUMB]],
            ['PATCH', '/photos/'.$pid, ['headers' => ApiTestCase::h($code), 'json' => ['label' => 'Käse']]],
            ['DELETE', '/photos/'.$pid, ['headers' => ApiTestCase::h($code)]],
        ];

        foreach ($changes as [$method, $path, $options]) {
            $since = EventsTestHelpers::revision(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));

            $started = microtime(true);
            ApiTestCase::assertStatusCode(ApiTestCase::request($method, $path, $options), 200);
            $poll = EventsTestHelpers::poll($code, $since);
            $elapsed = microtime(true) - $started;

            ApiTestCase::assertStatusCode($poll, 200);
            expect($poll->json)->toBe(['revision' => $since + 1])
                // woken at once, long before the 3 s timeout
                ->and($elapsed)->toBeLessThan(2.0);
        }
    });

    it('test_events_immediate_wake_and_timeout — a newer revision returns at once, an unchanged one after the long-poll timeout', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '3']);
        $code = ApiTestCase::createList();
        ApiTestCase::assertStatusCode(
            ApiTestCase::request('POST', '/items', ['headers' => ApiTestCase::h($code), 'json' => ['text' => 'Milch']]),
            200,
        );
        $r = EventsTestHelpers::poll($code, 0);
        ApiTestCase::assertStatusCode($r, 200);
        expect($r->json)->toBe(['revision' => 1]);

        $started = microtime(true);
        ApiTestCase::addItem('Brot', $code);
        $poll = EventsTestHelpers::poll($code, 1);
        $elapsed = microtime(true) - $started;
        ApiTestCase::assertStatusCode($poll, 200);
        expect($poll->json)->toBe(['revision' => 2])
            ->and($elapsed)->toBeLessThan(2.5);
        $current = EventsTestHelpers::revision($poll);

        // a long poll of 1 s (the Python test uses 0.2 s): nothing newer than the current revision
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '1']);
        ApiTestCase::bootTestKernel();
        $started = microtime(true);
        $r = EventsTestHelpers::poll($code, $current);
        $elapsed = microtime(true) - $started;
        ApiTestCase::assertStatusCode($r, 200);
        expect($r->json)->toBe(['revision' => $current])
            ->and($elapsed)->toBeGreaterThan(0.95)
            ->and($elapsed)->toBeLessThan(2.0);
    });

    it('test_events_404_when_list_removed_by_cleanup — a list the cleanup removed answers 404 list_not_found', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '3']);
        $code = ApiTestCase::createList();

        // the poll is open; cleanup runs "later": the empty list is 31 days old by then
        expect(EventsTestHelpers::cleanupService()->runOnce(EventsTestHelpers::now() + 31 * EventsTestHelpers::DAY))->toBe(1);

        $poll = EventsTestHelpers::poll($code, 0);
        ApiTestCase::assertStatusCode($poll, 404);
        expect($poll->json)->toBe(['detail' => 'list_not_found']);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 404);
    });

    it('extra: a long poll over the per-list cap answers 429 at once', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_EVENTS_PER_LIST' => '1']);
        ['code' => $code, 'id' => $id] = EventsTestHelpers::pollableList();

        // The only slot of the list is taken: the poll must not wait for the long poll of 25 s.
        $refused = EventsTestHelpers::holding("wek:events:list:$id:0", static function () use ($code): ApiResponse {
            $started = microtime(true);
            $response = EventsTestHelpers::poll($code, 0);
            expect(microtime(true) - $started)->toBeLessThan(2);

            return $response;
        });

        expect($refused->status)->toBe(429)
            ->and($refused->json)->toBe(['detail' => 'rate_limited'])
            ->and($refused->headers['retry-after'] ?? null)->toBe('5')
            ->and($refused->headers['cache-control'] ?? null)->toBe('no-store');

        // The slot is free again: the next poll is answered as usual.
        expect(EventsTestHelpers::poll($code, 0)->json)->toBe(['revision' => 1]);
    });


    it('extra: a taken slot does not block the other slots of the list', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_EVENTS_PER_LIST' => '2']);
        ['code' => $code, 'id' => $id] = EventsTestHelpers::pollableList();

        // Another connection holds the first slot: the poll takes the second and is answered as usual.
        $answered = EventsTestHelpers::holding("wek:events:list:$id:0", static function () use ($code): ApiResponse {
            return EventsTestHelpers::poll($code, 0);
        });

        expect($answered->status)->toBe(200)
            ->and($answered->json)->toBe(['revision' => 1]);
    });
    it('extra: the total cap counts all lists', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_EVENTS_PER_LIST' => '4', 'WOCHENEINKAUF_EVENTS_TOTAL' => '1']);
        $list = EventsTestHelpers::pollableList();

        // The only slot of the server is taken, by a poll of another list.
        $refused = EventsTestHelpers::holding('wek:events:total:0', static fn (): ApiResponse => EventsTestHelpers::poll($list['code'], 0));

        expect($refused->status)->toBe(429)
            ->and($refused->json)->toBe(['detail' => 'rate_limited'])
            ->and($refused->headers['retry-after'] ?? null)->toBe('5');

        // The refused poll gave the slot of its own list back.
        $other = ApiTestCase::secondConnection();
        Assert::assertSame(1, $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => "wek:events:list:{$list['id']}:0"]));
        $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => "wek:events:list:{$list['id']}:0"]);
    });

    it('extra: a finished poll releases its slot', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_EVENTS_PER_LIST' => '1', 'WOCHENEINKAUF_LONG_POLL_SECONDS' => '1']);
        ['code' => $code, 'id' => $id] = EventsTestHelpers::pollableList();

        // Two polls one after the other under a cap of one; the second waits for its timeout of 1 s.
        expect(EventsTestHelpers::poll($code, 0)->json)->toBe(['revision' => 1]);
        expect(EventsTestHelpers::poll($code, 1)->json)->toBe(['revision' => 1]);

        $other = ApiTestCase::secondConnection();
        Assert::assertSame(1, $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => "wek:events:list:$id:0"]), 'Expected the slot of the list to be free after the polls');
        $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => "wek:events:list:$id:0"]);
    });

    it('extra: cap 0 means unlimited', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_EVENTS_PER_LIST' => '0']);
        $list = EventsTestHelpers::pollableList();

        // The slot that a cap of one would use is taken: a cap of 0 does not look at it.
        $poll = EventsTestHelpers::holding("wek:events:list:{$list['id']}:0", static fn (): ApiResponse => EventsTestHelpers::poll($list['code'], 0));

        expect($poll->status)->toBe(200)
            ->and($poll->json)->toBe(['revision' => 1]);
    });
});
