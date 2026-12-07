<?php

declare(strict_types=1);

namespace App\Cleanup;

use App\Config\Settings;
use App\Photo\PhotoStorage;
use App\Store\Store;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;

/**
 * Port of run_once in app/cleanup.py: deletes inactive lists together with
 * their photo directories, and orphaned photos together with their files.
 * Expired share bundles and old undo receipts go in the same pass.
 *
 * Logs counts only, never names, codes or contents. The cadence of the Python
 * cleanup loop lives in CleanupTerminateListener.
 */
final readonly class CleanupService
{
    public function __construct(
        private Store $store,
        private PhotoStorage $photos,
        private PruneableInterface $bucketPool,
        private Settings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * One cleanup pass at $now; returns the number of deleted lists.
     *
     * A failed pass is logged and counts as a run, as in the Python loop: the
     * next pass runs at the next interval, not after every response.
     */
    public function runOnce(int $now): int
    {
        try {
            return $this->pass($now);
        } catch (\Throwable $failure) {
            $this->logger->error('cleanup failed', ['exception' => $failure]);

            return 0;
        }
    }

    private function pass(int $now): int
    {
        $settings = $this->settings;

        $ids = $this->store->deleteExpired($now, $settings->cleanupEmptyDays, $settings->cleanupIdleDays);
        if ($ids !== []) {
            // Rows are committed away first: a crash before this line leaves orphaned files, never rows pointing at missing ones.
            $this->photos->removeListDirs($ids);
            $this->logger->info('cleanup: deleted {count} inactive list(s)', ['count' => \count($ids)]);
        }

        // Orphaned photos are invisible to clients, so nobody waits for them.
        $photos = $this->store->deleteOrphanedPhotos($now - $settings->photoGraceMinutes * 60);
        if ($photos !== []) {
            $this->store->removePhotoFiles($photos);
            $this->logger->info('cleanup: deleted {count} orphaned photo(s)', ['count' => \count($photos)]);
        }

        // Python prunes the buckets that are full again from its own 60 s loop
        // (app/main.py:727-731); PHP has no such process, so the pass lets the
        // pool delete its expired rows, which expire exactly when full again.
        $this->bucketPool->prune();

        return \count($ids);
    }
}
