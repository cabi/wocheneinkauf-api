<?php

declare(strict_types=1);

namespace App\RateLimit;

use App\Config\Settings;
use App\Exception\RateLimited;
use Symfony\Component\HttpFoundation\Request;

/**
 * The rate limits of the HTTP API: one continuous bucket per limit, as in
 * app/ratelimit.py. A bucket belongs to a client, the salted hash of its IP
 * address (ClientKeyHasher), or to a list. A limit of 0 switches the bucket
 * off: the limiter then stores nothing and refuses nobody.
 *
 * Each hit method answers 429 (RateLimited, with Retry-After) when the bucket
 * is used up, otherwise it counts the request.
 */
final readonly class RateLimitService
{
    private const MINUTE = 60.0;
    private const HOUR = 3600.0;
    private const DAY = 86400.0;

    public function __construct(
        private ContinuousBucketLimiter $limiter,
        private ClientKeyHasher $hasher,
        private Settings $settings,
    ) {
    }

    /**
     * Counts a created list in both create buckets. The buckets are checked
     * before anything is counted, so a refused request leaves them as they are.
     */
    public function hitCreate(Request $request): void
    {
        $client = $this->clientKey($request);
        $settings = $this->settings;

        $this->deny($this->limiter->peek('create_hour', $client, $settings->rateCreatePerHour, self::HOUR));
        $this->deny($this->limiter->peek('create_day', $client, $settings->rateCreatePerDay, self::DAY));

        $this->limiter->hit('create_hour', $client, $settings->rateCreatePerHour, self::HOUR);
        $this->limiter->hit('create_day', $client, $settings->rateCreatePerDay, self::DAY);
    }

    /** Counts a change to the list: each write to the list's data. */
    public function hitWrites(int $listId): void
    {
        $this->deny($this->limiter->hit('writes', (string) $listId, $this->settings->rateWritesPerMinute, self::MINUTE));
    }

    /** Counts an uploaded photo of the list. */
    public function hitPhotos(int $listId): void
    {
        $this->deny($this->limiter->hit('photos', (string) $listId, $this->settings->ratePhotosPerHour, self::HOUR));
    }

    /** Counts a created bundle. */
    public function hitBundles(Request $request): void
    {
        $this->deny($this->limiter->hit('bundles', $this->clientKey($request), $this->settings->rateBundlesPerHour, self::HOUR));
    }

    /** Counts a request that named an unknown list or bundle; the 404 follows when this passes. */
    public function hitNotFound(Request $request): void
    {
        $this->deny($this->limiter->hit('not_found', $this->clientKey($request), $this->settings->rateNotFoundPerMinute, self::MINUTE));
    }

    private function clientKey(Request $request): string
    {
        return $this->hasher->key($request->getClientIp() ?? '');
    }

    private function deny(?float $retryAfter): void
    {
        if ($retryAfter !== null) {
            throw new RateLimited(max(1, (int) ceil($retryAfter)));
        }
    }
}
