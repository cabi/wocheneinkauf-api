<?php

declare(strict_types=1);

namespace App\Cleanup;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Remembers when the cleanup pass ran last, for all worker processes.
 *
 * PHP resets static properties after every request under FPM and under the
 * built-in web server, so a static lets every worker run the pass after its
 * first response. The database is the only state that all workers share.
 * Python needs nothing like it: cleanup.loop() (app/cleanup.py) keeps the
 * state in the memory of its single process.
 *
 * The item never expires, so pruning the pool leaves it alone.
 */
final readonly class CleanupSchedule
{
    private const LAST_RUN = 'last_run';

    public function __construct(
        private CacheItemPoolInterface $pool,
    ) {
    }

    /** The time of the last run, or null when no pass ran yet. */
    public function lastRun(): ?int
    {
        $item = $this->pool->getItem(self::LAST_RUN);
        $lastRun = $item->isHit() ? $item->get() : null;

        return \is_int($lastRun) ? $lastRun : null;
    }

    public function mark(int $now): void
    {
        $item = $this->pool->getItem(self::LAST_RUN);
        $item->set($now);
        $this->pool->save($item);
    }
}
