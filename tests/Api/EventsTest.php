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
 * real, because the poller sleeps for real.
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
});
