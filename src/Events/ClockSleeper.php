<?php

declare(strict_types=1);

namespace App\Events;

use Symfony\Component\Clock\ClockInterface;

/**
 * The sleeper of the poller in the application: the native clock sleeps for
 * real, a MockClock (ClockSensitiveTrait::mockTime()) moves its time forward
 * instead, so a test with a mocked clock never waits.
 */
final readonly class ClockSleeper implements SleeperInterface
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function sleep(float $seconds): void
    {
        $this->clock->sleep($seconds);
    }
}
