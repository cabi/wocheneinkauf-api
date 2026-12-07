<?php

declare(strict_types=1);

namespace App\RateLimit;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Runs a bucket update under a MariaDB named lock, on the given connection.
 *
 * Python needs no lock: app/ratelimit.py runs in one single-threaded process,
 * so its check-and-take is atomic. PHP-FPM workers run in parallel and share
 * the bucket rows through the database, so two workers that read the same
 * bucket both take the last token unless the read-modify-write is serialized.
 *
 * The lock is a soft guard. When it is not acquired within the timeout, the
 * critical section runs anyway and an error is logged: one request over the
 * limit costs less than a refused request.
 *
 * The error level is deliberate: the request waited for the whole timeout
 * and a limit may have been exceeded, and the production log handler
 * (fingers_crossed at error level) would drop a warning.
 */
final readonly class BucketLock
{
    public const DEFAULT_TIMEOUT = 2.0;

    public function __construct(
        private Connection $connection,
        private float $timeoutSeconds = self::DEFAULT_TIMEOUT,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** The lock name of a bucket id: MariaDB limits a lock name to 64 characters, a bucket id is not. */
    public static function name(string $id): string
    {
        return 'wek:rate:'.substr(hash('sha256', $id), 0, 48);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $critical
     *
     * @return T
     */
    public function run(string $id, \Closure $critical): mixed
    {
        $name = self::name($id);

        // 1 = acquired, 0 = timed out, NULL = an error in the lock thread of MariaDB.
        $result = $this->connection->fetchOne('SELECT GET_LOCK(:name, :timeout)', ['name' => $name, 'timeout' => $this->timeoutSeconds]);
        $acquired = $result === 1 || $result === '1';

        if (! $acquired) {
            $this->logger?->error('rate limit bucket lock not acquired', ['id' => $id]);
        }

        try {
            return $critical();
        } finally {
            if ($acquired) {
                $this->connection->executeQuery('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
            }
        }
    }
}
