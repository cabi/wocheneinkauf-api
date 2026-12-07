<?php

declare(strict_types=1);

namespace App\Events;

/**
 * Pauses the calling process for the given number of seconds.
 *
 * The poller's seam: a double can change the database before the pause ends.
 */
interface SleeperInterface
{
    public function sleep(float $seconds): void;
}
