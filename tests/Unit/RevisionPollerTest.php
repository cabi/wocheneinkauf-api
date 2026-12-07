<?php

declare(strict_types=1);

use App\Events\RevisionPoller;
use App\Events\RevisionReader;
use App\Events\SleeperInterface;
use App\Tests\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\MockClock;

/*
 * Ports of every test of tests/test_notifier.py (wocheneinkauf-api-docker), re-expressed
 * on the poller of plan decision 9:
 *
 * - test_returns_immediately_when_newer (test_notifier.py:20)
 * - test_returns_none_when_list_vanished (test_notifier.py:27)
 * - test_wakes_on_notify (test_notifier.py:32)
 * - test_notify_other_list_does_not_wake (test_notifier.py:45)
 * - test_timeout_returns_current_revision (test_notifier.py:56)
 * - test_notify_between_register_and_read_not_lost (test_notifier.py:66)
 * - test_spurious_notify_keeps_waiting (test_notifier.py:83)
 * - test_many_waiters_and_cleanup (test_notifier.py:96)
 * - test_cancelled_waiter_is_removed (test_notifier.py:109)
 * - test_list_deleted_while_waiting (test_notifier.py:119)
 *
 * Python class `app.notifier.Notifier` (asyncio events, `notify(list_id)`) -> PHP
 * `App\Events\RevisionPoller` (polls the list revision, sleeps between the reads).
 * These tests fix the constructor and the method signature:
 *
 * - new RevisionPoller(RevisionReader $reader, ClockInterface $clock, SleeperInterface $sleeper)
 * - new RevisionReader(Connection $connection)
 * - wait(int $listId, int $since, ?float $timeout) -> ?int
 *     null when the list row is gone, else the first revision > since or the current
 *     revision at the deadline; between two reads it sleeps min(1 s, time left).
 *
 * The list rows are real rows of the test database (second DBAL connection). A Python
 * `notify(list_id)` is a revision bump that the sleeper applies before the poller's
 * sleep; a bump that changes nothing is a "spurious notify". Python's `waiting(n)`
 * (number of registered waiters) has no polling counterpart: "no waiters left" is
 * "no sleep requested after the wait returned".
 */

/**
 * Sleeper double: records every sleep and lets a test change the database before it.
 * It does not name App\Events\SleeperInterface here: a declared interface must exist when
 * the file is loaded, and that would fail every test of the run. sleeper() does the wiring.
 */
final class RevisionPollerTestSleeper
{
    /** @var list<float> the seconds the poller asked to sleep, in order */
    public array $requests = [];

    /** Seconds the fake actually moved the clock. */
    public float $advanced = 0.0;

    /** @var list<callable(float): void> */
    private array $script = [];

    public function __construct(private readonly MockClock $clock)
    {
    }

    /** Runs before the poller's next sleep instead of moving the clock. */
    public function onNextSleep(callable $action): void
    {
        $this->script[] = $action;
    }

    public function sleep(float|int $seconds): void
    {
        $this->requests[] = (float) $seconds;

        $action = $this->script[0] ?? null;
        if ($action !== null) {
            \array_shift($this->script);
            $action((float) $seconds);

            return;
        }

        $this->advance((float) $seconds);
    }

    public function advance(float $seconds): void
    {
        $this->clock->sleep($seconds);
        $this->advanced += $seconds;
    }
}

final class RevisionPollerTestHelpers
{
    public static function seedList(Connection $connection, int $revision): int
    {
        $connection->executeStatement(
            'INSERT INTO lists (key_hash, name, revision, created_at, last_access_at) VALUES (?, ?, ?, ?, ?)',
            [bin2hex(random_bytes(32)), 'Test', $revision, 1_800_000_000, 1_800_000_000],
        );

        return (int) $connection->lastInsertId();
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

    public static function revision(Connection $connection, int $listId): ?int
    {
        $value = $connection->fetchOne('SELECT revision FROM lists WHERE id = ?', [$listId]);
        if ($value === false) {
            return null;
        }

        return self::toInt($value);
    }

    public static function bump(Connection $connection, int $listId, int $revision): void
    {
        $connection->executeStatement('UPDATE lists SET revision = ? WHERE id = ?', [$revision, $listId]);
    }

    /** The recorder as the poller's sleeper (the interface is resolved when this runs). */
    public static function sleeper(RevisionPollerTestSleeper $recorder): SleeperInterface
    {
        return new class($recorder) implements SleeperInterface {
            public function __construct(private readonly RevisionPollerTestSleeper $recorder)
            {
            }

            public function sleep(float $seconds): void
            {
                $this->recorder->sleep($seconds);
            }
        };
    }
}

describe('test_notifier.py', function (): void {
    it('test_returns_immediately_when_newer — a revision newer than since returns at once', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 5);

        expect($poller->wait($listId, 4, 10.0))->toBe(5)
            ->and($sleeper->requests)->toBe([])
            ->and($sleeper->advanced)->toBe(0.0);
    });

    it('test_returns_none_when_list_vanished — a missing list row ends the wait with null', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));

        expect($poller->wait(1, 0, 10.0))->toBeNull()
            ->and($sleeper->requests)->toBe([]);
    });

    it('test_wakes_on_notify — a revision bump during the wait ends the wait at once', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 3);
        $sleeper->onNextSleep(
            static function () use ($connection, $listId): void {
                RevisionPollerTestHelpers::bump($connection, $listId, 4);
            },
        );

        expect($poller->wait($listId, 3, 10.0))->toBe(4)
            // the poller was waiting (one sleep so far) and the clock did not move
            ->and($sleeper->requests)->toBe([1.0])
            ->and($sleeper->advanced)->toBe(0.0)
            ->and(RevisionPollerTestHelpers::revision($connection, $listId))->toBe(4);
    });

    it('test_notify_other_list_does_not_wake — a bump on another list does not end the wait', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 3);
        $other = RevisionPollerTestHelpers::seedList($connection, 0);
        $sleeper->onNextSleep(
            static function () use ($connection, $other): void {
                RevisionPollerTestHelpers::bump($connection, $other, 1);
            },
        );

        // still not done after the other list changed: the wait runs into its timeout
        expect($poller->wait($listId, 3, 0.3))->toBe(3)
            ->and($sleeper->advanced)->toBeGreaterThanOrEqual(0.3)
            ->and(RevisionPollerTestHelpers::revision($connection, $other))->toBe(1);
    });

    it('test_timeout_returns_current_revision — nothing changed, so the wait ends at the deadline with the current revision', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 7);

        expect($poller->wait($listId, 7, 0.2))->toBe(7)
            ->and($sleeper->advanced)->toBeGreaterThanOrEqual(0.19)
            ->and($sleeper->advanced)->toBeLessThanOrEqual(0.2 + 1.0);
    });

    it('test_notify_between_register_and_read_not_lost — a bump that lands between two reads is not lost', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 1);
        // the first read sees 1 (not newer than since); then the new value lands
        $sleeper->onNextSleep(
            static function () use ($connection, $listId): void {
                RevisionPollerTestHelpers::bump($connection, $listId, 2);
            },
        );

        expect($poller->wait($listId, 1, 10.0))->toBe(2)
            ->and($sleeper->requests)->toBe([1.0])
            ->and($sleeper->advanced)->toBe(0.0);
    });

    it('test_spurious_notify_keeps_waiting — a wake-up without a change keeps waiting', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 3);
        $sleeper->onNextSleep(static function (): void {}); // notify(1) with nothing changed
        $sleeper->onNextSleep(
            static function () use ($connection, $listId): void {
                RevisionPollerTestHelpers::bump($connection, $listId, 4);
            },
        );

        expect($poller->wait($listId, 3, 10.0))->toBe(4)
            // not done after the spurious wake-up: two sleeps in total
            ->and($sleeper->requests)->toBe([1.0, 1.0])
            ->and($sleeper->advanced)->toBe(0.0);
    });

    it('test_many_waiters_and_cleanup — five waiters all see the same bump', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 0);
        $sleeper->onNextSleep(
            static function () use ($connection, $listId): void {
                RevisionPollerTestHelpers::bump($connection, $listId, 1);
            },
        );

        $results = [];
        for ($i = 0; $i < 5; $i++) {
            $results[] = $poller->wait($listId, 0, 10.0);
        }

        expect($results)->toBe([1, 1, 1, 1, 1])
            // the bump landed during the first wait, the other four return at once
            ->and($sleeper->requests)->toBe([1.0]);
    });

    it('test_cancelled_waiter_is_removed — an interrupt during the sleep propagates and leaves nothing behind', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 0);
        $sleeper->onNextSleep(static function (): void {
            throw new RuntimeException('cancelled');
        });

        expect(static fn () => $poller->wait($listId, 0, 10.0))->toThrow(RuntimeException::class, 'cancelled');

        // no waiter state is left behind: the next wait starts from scratch
        $sleeper->onNextSleep(
            static function () use ($connection, $listId): void {
                RevisionPollerTestHelpers::bump($connection, $listId, 1);
            },
        );
        expect($poller->wait($listId, 0, 10.0))->toBe(1)
            ->and($sleeper->requests)->toBe([1.0, 1.0]);
    });

    it('test_list_deleted_while_waiting — a list removed during the wait ends it with null', function (): void {
        $clock = new MockClock('@1000');
        $sleeper = new RevisionPollerTestSleeper($clock);
        $connection = ApiTestCase::secondConnection();
        $poller = new RevisionPoller(new RevisionReader($connection), $clock, RevisionPollerTestHelpers::sleeper($sleeper));
        $listId = RevisionPollerTestHelpers::seedList($connection, 2);
        $sleeper->onNextSleep(
            static function () use ($connection, $listId): void {
                $connection->executeStatement('DELETE FROM lists WHERE id = ?', [$listId]);
            },
        );

        expect($poller->wait($listId, 2, 10.0))->toBeNull()
            ->and($sleeper->requests)->toBe([1.0]);
    });
});
