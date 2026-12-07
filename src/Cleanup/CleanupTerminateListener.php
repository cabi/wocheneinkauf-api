<?php

declare(strict_types=1);

namespace App\Cleanup;

use App\Config\Settings;
use App\Http\SchemaGateListener;
use App\Schema\SchemaStatus;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs the cleanup after a response, in place of the Python cleanup loop: at
 * the first response, then whenever WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES
 * passed since the previous run. PHP resets static properties after every
 * request, so the last run is kept in the database (CleanupSchedule), once for
 * all worker processes; the loop of Python keeps it in the memory of one
 * process. Two workers that see the interval pass at the same time may both
 * run: runOnce() is idempotent, so that is harmless.
 *
 * A database with a pending migration gets no pass, because the tables the
 * pass deletes from may not exist yet. The pass runs at the next response
 * after the migration.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class CleanupTerminateListener
{
    public function __construct(
        private readonly CleanupService $cleanup,
        private readonly CleanupSchedule $schedule,
        private readonly SchemaStatus $schema,
        private readonly Settings $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        if (! $this->schemaIsCurrent($event)) {
            return;
        }

        $now = $this->clock->now()->getTimestamp();
        if (! self::isDue($this->schedule->lastRun(), $now, $this->settings->cleanupIntervalMinutes * 60)) {
            return;
        }

        // Marked before the run: a failed run counts as a run.
        $this->schedule->mark($now);
        $this->cleanup->runOnce($now);
    }

    /**
     * An API request carries the answer of the schema gate (SchemaGateListener),
     * so its cleanup check costs no query of its own. The web shell, the setup
     * endpoint and a disabled gate leave the answer unset: the schema is asked
     * here.
     */
    private function schemaIsCurrent(TerminateEvent $event): bool
    {
        $answer = $event->getRequest()->attributes->get(SchemaGateListener::SCHEMA_CURRENT_ATTRIBUTE);
        if ($answer !== null) {
            return (bool) $answer;
        }

        try {
            return $this->schema->isCurrent();
        } catch (\Throwable) {
            // A database that does not answer has no schema to compare: nothing to clean up.
            // The API requests report the outage.
            return false;
        }
    }

    /** True when no cleanup ran yet, or when $intervalSeconds passed since the last run. */
    public static function isDue(?int $lastRun, int $now, int $intervalSeconds): bool
    {
        return $lastRun === null || $now - $lastRun >= $intervalSeconds;
    }
}
