<?php

declare(strict_types=1);

namespace App\Exception;

/** Port of rate_limited(): too many requests; Retry-After carries the wait in whole seconds, at least 1. */
final class RateLimited extends ApiException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(429, 'rate_limited');
    }
}
