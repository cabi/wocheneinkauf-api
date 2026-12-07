<?php

declare(strict_types=1);

namespace App\Cleanup;

use App\Config\Settings;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs the cleanup after a response, in place of the Python cleanup loop: at
 * the first response of a process, then whenever WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES
 * passed since the previous run. The last run is kept per process, like the
 * loop state of one Python process. runOnce() is idempotent, so several
 * processes cleaning up at the same time are harmless.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class CleanupTerminateListener
{
    private static ?int $lastRun = null;

    public function __construct(
        private readonly CleanupService $cleanup,
        private readonly Settings $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    /** The terminate event carries nothing the cleanup needs; the clock and the settings say when to run. */
    public function __invoke(): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (!self::isDue(self::$lastRun, $now, $this->settings->cleanupIntervalMinutes * 60)) {
            return;
        }

        // Set before the run: a failed run counts as a run.
        self::$lastRun = $now;
        $this->cleanup->runOnce($now);
    }

    /** True when this process ran no cleanup yet, or when $intervalSeconds passed since the last run. */
    public static function isDue(?int $lastRun, int $now, int $intervalSeconds): bool
    {
        return $lastRun === null || $now - $lastRun >= $intervalSeconds;
    }
}
