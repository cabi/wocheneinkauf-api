<?php

declare(strict_types=1);

namespace App\RateLimit;

use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Port of Python's app.ratelimit.RateLimiter: token buckets that refill
 * continuously, one bucket per `$bucket` name and `$key`. The state of every
 * bucket is saved in the storage under the id `$bucket:$key`.
 *
 * Python runs in one process, php-fpm workers run in parallel: hit() runs its
 * read-modify-write under a BucketLock when one is given (the container's
 * limiter has one), so that two workers cannot both take the last token.
 */
final class ContinuousBucketLimiter
{
    /** @var array<string, true> ids of the buckets saved through this limiter; the storage cannot list them */
    private array $savedIds = [];

    public function __construct(
        private readonly StorageInterface $storage,
        private readonly ClockInterface $clock,
        private readonly ?BucketLock $lock = null,
    ) {
    }

    /**
     * Take one token: null = allowed, else the seconds until the next token.
     *
     * `$limit` tokens per `$perSeconds`, refilled continuously; a burst of up to
     * `$limit` is allowed. A `$limit` of 0 or less means no limit. A denied hit
     * takes nothing, so retrying clients are not locked out for longer.
     */
    public function hit(string $bucket, string $key, int $limit, float $perSeconds): ?float
    {
        if ($limit <= 0) {
            return null;
        }

        $id = $bucket.':'.$key;

        if ($this->lock !== null) {
            return $this->lock->run($id, fn (): ?float => $this->take($id, $limit, $perSeconds));
        }

        return $this->take($id, $limit, $perSeconds);
    }

    private function take(string $id, int $limit, float $perSeconds): ?float
    {
        $now = $this->now();
        $rate = $limit / $perSeconds;
        $capacity = (float) $limit;
        $state = $this->fetch($id)?->refilled($now, $rate, $capacity) ?? BucketState::full($id, $now, $rate, $capacity);
        $retryAfter = $state->retryAfter();

        // A denied hit is saved as well: Python moves the bucket's timestamp to now on every hit, allowed or not.
        $this->save($retryAfter === null ? $state->take() : $state);

        return $retryAfter;
    }

    /** Like hit() but takes nothing: null = a hit would be allowed. An unknown bucket is full. */
    public function peek(string $bucket, string $key, int $limit, float $perSeconds): ?float
    {
        if ($limit <= 0) {
            return null;
        }

        $state = $this->fetch($bucket.':'.$key);
        if ($state === null) {
            return null;
        }

        return $state->refilled($this->now(), $limit / $perSeconds, (float) $limit)->retryAfter();
    }

    /** Forget the buckets that are full again, which are the same as unused ones. */
    public function prune(?float $now = null): void
    {
        $now ??= $this->now();

        foreach (array_keys($this->savedIds) as $id) {
            $state = $this->fetch($id);
            if ($state === null || $state->isFullAt($now)) {
                $this->storage->delete($id);
                unset($this->savedIds[$id]);
            }
        }
    }

    private function fetch(string $id): ?BucketState
    {
        $state = $this->storage->fetch($id);

        return $state instanceof BucketState ? $state : null;
    }

    private function save(BucketState $state): void
    {
        $this->storage->save($state);
        $this->savedIds[$state->getId()] = true;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
