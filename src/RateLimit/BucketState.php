<?php

declare(strict_types=1);

namespace App\RateLimit;

use Symfony\Component\RateLimiter\LimiterStateInterface;

/**
 * The stored state of one continuous token bucket: `$tokens` were available at
 * `$updatedAt`, and the bucket gains `$rate` tokens per second up to `$capacity`.
 * Port of the `[tokens, last, rate, cap]` list of Python's app.ratelimit.RateLimiter.
 *
 * Immutable: a change returns a new state, which the limiter saves. The storage
 * serializes the object natively, so the property names are part of the stored
 * format.
 */
final readonly class BucketState implements LimiterStateInterface, \JsonSerializable
{
    public function __construct(
        private string $id,
        private float $tokens,
        private float $updatedAt,
        private float $rate,
        private float $capacity,
    ) {
    }

    public static function full(string $id, float $now, float $rate, float $capacity): self
    {
        return new self($id, $capacity, $now, $rate, $capacity);
    }

    /** The refill since $updatedAt, credited at $rate and capped at $capacity, with the timestamp moved to $now. */
    public function refilled(float $now, float $rate, float $capacity): self
    {
        return new self($this->id, min($capacity, $this->tokens + ($now - $this->updatedAt) * $rate), $now, $rate, $capacity);
    }

    public function take(): self
    {
        return new self($this->id, $this->tokens - 1, $this->updatedAt, $this->rate, $this->capacity);
    }

    /** Seconds until a token is available; null when a hit would be allowed now. */
    public function retryAfter(): ?float
    {
        if ($this->tokens >= 1) {
            return null;
        }

        return (1 - $this->tokens) / $this->rate;
    }

    /** Whether the bucket has refilled to capacity at $now, which makes it the same as an unused one. */
    public function isFullAt(float $now): bool
    {
        return $this->tokens + ($now - $this->updatedAt) * $this->rate >= $this->capacity;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Seconds until the bucket is full again even if nothing more is taken
     * from it: the window of the bucket. After that the storage may forget the
     * bucket, because a fresh one would be the same. The remaining time until
     * full would be shorter, but the storage measures it in real time while the
     * refill follows the injected clock; a row that is gone too early turns
     * into a full bucket.
     */
    public function getExpirationTime(): int
    {
        return (int) ceil($this->capacity / $this->rate);
    }

    /** @return array{id: string, tokens: float, updated_at: float, rate: float, capacity: float} */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'tokens' => $this->tokens,
            'updated_at' => $this->updatedAt,
            'rate' => $this->rate,
            'capacity' => $this->capacity,
        ];
    }
}
