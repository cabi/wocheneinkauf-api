<?php

declare(strict_types=1);

namespace App\Events;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Long poll on a list's revision: the polling replacement for the Python
 * notifier's asyncio events. Every iteration reads the revision, so a write
 * that lands between two reads is seen by the next one and cannot be lost.
 */
final readonly class RevisionPoller
{
    /** Longest pause between two reads; the time left shortens it. */
    private const POLL_SECONDS = 1.0;

    public function __construct(
        private readonly RevisionReader $reader,
        private readonly ClockInterface $clock,
        private readonly SleeperInterface $sleeper,
    ) {
    }

    /**
     * Returns the first revision greater than $since, or the current revision
     * once $timeout seconds passed. Returns null when the list row is gone.
     * A null timeout has no deadline and waits until one of the two happens.
     */
    public function wait(int $listId, int $since, ?float $timeout): ?int
    {
        $deadline = $timeout === null ? null : self::microseconds($this->clock->now()) + (int) round($timeout * 1_000_000);

        while (true) {
            $revision = $this->reader->read($listId);
            if ($revision === null || $revision > $since) {
                return $revision;
            }

            $remaining = $this->secondsLeft($deadline);
            if ($remaining <= 0.0) {
                return $revision;
            }

            $this->sleeper->sleep(min(self::POLL_SECONDS, $remaining));
        }
    }

    /** Seconds until the deadline, or the poll interval when the wait has no deadline. */
    private function secondsLeft(?int $deadline): float
    {
        if ($deadline === null) {
            return self::POLL_SECONDS;
        }

        return ($deadline - self::microseconds($this->clock->now())) / 1_000_000;
    }

    /**
     * The time as integer microseconds, so that a sleep of exactly the time
     * left ends exactly at the deadline.
     */
    private static function microseconds(DateTimeImmutable $now): int
    {
        return $now->getTimestamp() * 1_000_000 + $now->getMicrosecond();
    }
}
