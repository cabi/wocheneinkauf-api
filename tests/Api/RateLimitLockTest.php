<?php

declare(strict_types=1);

use App\RateLimit\BucketLock;
use App\RateLimit\ContinuousBucketLimiter;
use App\Tests\ApiTestCase;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Assert;

/*
 * PHP only, no Python twin: Python's server is one single-threaded process
 * (app/ratelimit.py keeps its buckets in memory), php-fpm workers run in
 * parallel. The bucket update of hit() runs under a MariaDB named lock
 * (src/RateLimit/BucketLock.php). The lock is a soft guard: a worker that
 * does not get it within the timeout runs the update anyway and logs one
 * error.
 *
 * A second connection to the test database (ApiTestCase::secondConnection())
 * plays the worker that holds the lock.
 */

final class RateLimitLockHelpers
{
    /**
     * A service of the test container. The lookup goes through a callable: the
     * Symfony rules of PHPStan would otherwise check the id against the compiled
     * container (tests/Api/CleanupCadenceTest.php).
     *
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    public static function service(string $id): object
    {
        $get = ApiTestCase::serviceContainer()->get(...);
        $service = $get($id);
        if (! $service instanceof $id) {
            Assert::fail(sprintf('Expected a %s at the service "%s" of the test container, got %s.', $id, $id, get_debug_type($service)));
        }

        return $service;
    }

    /** The lock of the container's connection, with a timeout of half a second and a log to count the errors of. */
    public static function lock(TestHandler $log): BucketLock
    {
        return new BucketLock(self::service(Connection::class), 0.5, new Logger('lock', [$log]));
    }
}

it('extra: a bucket update waits for the lock another connection holds, then runs anyway and logs one error', function (): void {
    $id = 'writes:lock-test';
    $name = BucketLock::name($id);
    $other = ApiTestCase::secondConnection();

    Assert::assertSame(1, $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $name]));

    $log = new TestHandler();
    $lock = RateLimitLockHelpers::lock($log);

    $start = microtime(true);
    $result = $lock->run($id, static fn (): int => 7);
    $elapsed = microtime(true) - $start;
    Assert::assertSame(7, $result);
    Assert::assertGreaterThanOrEqual(0.5, $elapsed, 'the lock was waited for');
    Assert::assertLessThan(2.5, $elapsed);
    $errors = $log->getRecords();
    Assert::assertCount(1, $errors);
    Assert::assertSame(Level::Error, $errors[0]->level);
    Assert::assertSame('rate limit bucket lock not acquired', $errors[0]->message);
    Assert::assertSame(['id' => $id], $errors[0]->context);

    // The update ran without the lock, so the other connection still holds it.
    Assert::assertSame(1, $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $name]));

    $start = microtime(true);
    $lock->run($id, static fn (): int => 8);
    Assert::assertLessThan(0.5, microtime(true) - $start, 'a free lock is taken at once');
    Assert::assertCount(1, $log->getRecords());

    // The lock was released after the update.
    Assert::assertSame(1, $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $name]));
    Assert::assertSame(1, $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $name]));
});

it('extra: the limiter of the container takes its bucket under the lock', function (): void {
    $name = BucketLock::name('writes:lock-test');
    $other = ApiTestCase::secondConnection();
    Assert::assertSame(1, $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $name]));

    try {
        $limiter = RateLimitLockHelpers::service(ContinuousBucketLimiter::class);
        $start = microtime(true);
        $retryAfter = $limiter->hit('writes', 'lock-test', 3, 60.0);
        $elapsed = microtime(true) - $start;

        Assert::assertNull($retryAfter);
        Assert::assertGreaterThanOrEqual(BucketLock::DEFAULT_TIMEOUT - 0.2, $elapsed, 'hit() waited for the lock');
    } finally {
        $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
    }
});
