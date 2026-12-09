<?php

declare(strict_types=1);

use App\RateLimit\ContinuousBucketLimiter;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/*
 * Ports of the bucket tests of tests/test_ratelimit.py (wocheneinkauf-api-docker):
 *
 * - test_allow_then_deny_with_retry_after (test_ratelimit.py:14)
 * - test_denied_hit_does_not_consume (test_ratelimit.py:28)
 * - test_refill_capped_at_limit (test_ratelimit.py:38)
 * - test_keys_and_buckets_are_independent (test_ratelimit.py:48)
 * - test_limit_zero_is_off (test_ratelimit.py:56)
 * - test_prune_drops_full_buckets_only (test_ratelimit.py:62)
 * - test_peek_does_not_consume (test_ratelimit.py:97)
 *
 * The ip_key tests (test_ratelimit.py:80 and test_ratelimit.py:91) live in
 * tests/Unit/ClientKeyHasherTest.php.
 *
 * Python class `app.ratelimit.RateLimiter` -> PHP `App\RateLimit\ContinuousBucketLimiter`
 * (plan decision 5). The plan fixes the math and the storage; these tests also
 * fix the constructor and the method signatures:
 *
 * - new ContinuousBucketLimiter(StorageInterface $storage, ClockInterface $clock)
 * - hit(bucket, key, limit, perSeconds) -> ?float    null = allowed, else seconds until a token is back
 * - peek(bucket, key, limit, perSeconds) -> ?float   the same, without consuming or saving
 * - prune(?float $now = null) -> void                drops the buckets that are full again
 *
 * Python's `len(rl)` (the number of stored buckets) is `count()` of the storage
 * double below. Python's `pytest.approx(x)` is `assertEqualsWithDelta(x, …, 1e-9)`.
 */

/** StorageInterface double that keeps every saved bucket state, so a test can count them. */
final class RateLimiterTestStorage implements StorageInterface
{
    /** @var array<string, LimiterStateInterface> */
    public array $states = [];

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->states[$limiterState->getId()] = $limiterState;
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        return $this->states[$limiterStateId] ?? null;
    }

    public function delete(string $limiterStateId): void
    {
        unset($this->states[$limiterStateId]);
    }

    public function count(): int
    {
        return \count($this->states);
    }
}

describe('test_ratelimit.py', function (): void {
    it('test_allow_then_deny_with_retry_after — three hits pass, the fourth says when a token is back', function (): void {
        $clock = new MockClock('@1000');
        $limiter = new ContinuousBucketLimiter(new RateLimiterTestStorage(), $clock);

        for ($i = 0; $i < 3; $i++) {
            expect($limiter->hit('create', '1.2.3.4', 3, 60))->toBeNull();
        }

        // one token per 20 s
        Assert::assertEqualsWithDelta(20.0, $limiter->hit('create', '1.2.3.4', 3, 60), 1e-9);
        $clock->sleep(10);
        Assert::assertEqualsWithDelta(10.0, $limiter->hit('create', '1.2.3.4', 3, 60), 1e-9);
        $clock->sleep(10);
        expect($limiter->hit('create', '1.2.3.4', 3, 60))->toBeNull()
            ->and($limiter->hit('create', '1.2.3.4', 3, 60))->not->toBeNull();
    });

    it('test_denied_hit_does_not_consume — a denied hit leaves the bucket as it was', function (): void {
        $clock = new MockClock('@1000');
        $limiter = new ContinuousBucketLimiter(new RateLimiterTestStorage(), $clock);

        expect($limiter->hit('b', 'k', 1, 10))->toBeNull();

        for ($i = 0; $i < 5; $i++) {
            Assert::assertEqualsWithDelta(10.0, $limiter->hit('b', 'k', 1, 10), 1e-9);
        }

        $clock->sleep(10);
        expect($limiter->hit('b', 'k', 1, 10))->toBeNull();
    });

    it('test_refill_capped_at_limit — a long pause refills up to the limit, not beyond', function (): void {
        $clock = new MockClock('@1000');
        $limiter = new ContinuousBucketLimiter(new RateLimiterTestStorage(), $clock);

        expect($limiter->hit('b', 'k', 2, 10))->toBeNull();
        $clock->sleep(1000);
        expect($limiter->hit('b', 'k', 2, 10))->toBeNull()
            ->and($limiter->hit('b', 'k', 2, 10))->toBeNull()
            ->and($limiter->hit('b', 'k', 2, 10))->not->toBeNull();
    });

    it('test_keys_and_buckets_are_independent — every bucket and key has its own tokens', function (): void {
        $limiter = new ContinuousBucketLimiter(new RateLimiterTestStorage(), new MockClock('@1000'));

        expect($limiter->hit('create', 'a', 1, 60))->toBeNull()
            ->and($limiter->hit('create', 'a', 1, 60))->not->toBeNull()
            ->and($limiter->hit('create', 'b', 1, 60))->toBeNull()
            ->and($limiter->hit('notfound', 'a', 1, 60))->toBeNull();
    });

    it('test_limit_zero_is_off — a limit of 0 allows everything and stores no bucket', function (): void {
        $storage = new RateLimiterTestStorage();
        $limiter = new ContinuousBucketLimiter($storage, new MockClock('@1000'));

        for ($i = 0; $i < 1000; $i++) {
            expect($limiter->hit('create', 'a', 0, 60))->toBeNull();
        }

        expect($storage->count())->toBe(0);
    });

    it('test_prune_drops_full_buckets_only — pruning keeps every bucket that is not full again', function (): void {
        $clock = new MockClock('@1000');
        $storage = new RateLimiterTestStorage();
        $limiter = new ContinuousBucketLimiter($storage, $clock);

        $limiter->hit('b', 'old', 2, 10);
        $clock->sleep(3);
        $limiter->hit('b', 'new', 2, 10);
        $clock->sleep(3); // old: refilled after 5 s, new: not yet

        $limiter->prune((float) $clock->now()->format('U.u'));
        expect($storage->count())->toBe(1);

        // the surviving bucket still remembers its state
        $limiter->hit('b', 'new', 2, 10);
        expect($limiter->hit('b', 'new', 2, 10))->not->toBeNull();

        $limiter->prune(); // defaults to the clock
        $clock->sleep(100);
        $limiter->prune();
        expect($storage->count())->toBe(0);
    });

    it('test_peek_does_not_consume — peeking tells the wait time without using a token', function (): void {
        $clock = new MockClock('@1000');
        $storage = new RateLimiterTestStorage();
        $limiter = new ContinuousBucketLimiter($storage, $clock);

        expect($limiter->peek('b', 'k', 2, 10))->toBeNull(); // unknown bucket = full
        expect($storage->count())->toBe(0);
        expect($limiter->hit('b', 'k', 2, 10))->toBeNull();
        expect($limiter->peek('b', 'k', 2, 10))->toBeNull();
        expect($limiter->peek('b', 'k', 2, 10))->toBeNull();
        expect($limiter->hit('b', 'k', 2, 10))->toBeNull();
        Assert::assertEqualsWithDelta(5.0, $limiter->peek('b', 'k', 2, 10), 1e-9);

        $clock->sleep(5);
        expect($limiter->peek('b', 'k', 2, 10))->toBeNull()
            ->and($limiter->peek('b', 'k', 0, 10))->toBeNull(); // 0 = no limit
    });
});

/*
 * Not a port. The storage of the application is a database table whose rows
 * expire in real time, while the clock of the refill can stand still (every
 * test freezes it). A row that expires as soon as its bucket would be full
 * vanished under a slow test runner, and the hits that followed started over
 * with a full bucket (tests/Api/RateLimitTest.php, "writes").
 */
describe('extra: the storage forgets a bucket only when a fresh one is the same', function (): void {
    it('extra: a bucket outlives its window while its clock stands still', function (): void {
        $pool = ApiTestCase::serviceContainer()->get('app.rate_limit.bucket_pool');
        Assert::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        $limiter = new ContinuousBucketLimiter(new CacheStorage($pool), new MockClock('@1000'));
        expect($limiter->hit('writes', 'list-1', 120, 60))->toBeNull();

        // More real time than the first second of the bucket.
        usleep(1_100_000);

        for ($i = 0; $i < 119; ++$i) {
            expect($limiter->hit('writes', 'list-1', 120, 60))->toBeNull();
        }

        Assert::assertEqualsWithDelta(0.5, $limiter->hit('writes', 'list-1', 120, 60), 1e-9);
    });
});
