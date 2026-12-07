<?php

declare(strict_types=1);

use App\Cleanup\CleanupSchedule;
use App\Cleanup\CleanupService;
use App\Cleanup\CleanupTerminateListener;
use App\Config\Settings;
use App\Exception\SchemaOutdated;
use App\Http\SchemaGateListener;
use App\Photo\PhotoStorage;
use App\Schema\SchemaStatus;
use App\Store\Store;
use App\Tests\ApiTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Logger;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/*
 * The cleanup pass runs once per WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES,
 * however many worker processes answer requests. Python gets that from
 * cleanup.loop() (app/cleanup.py), a loop in the one server process, started
 * by the lifespan (app/main.py:727). The PHP port runs the pass after a
 * response (CleanupTerminateListener, kernel.terminate), and PHP resets
 * static properties after every request under FPM and the built-in web server.
 * With a static, every worker ran the pass after each of its responses, so
 * the last run lives in the database.
 *
 * Every request below goes through the schema gate and then through a fresh
 * terminate listener, which is what a worker starts from. A pass is counted
 * by the pruning that ends it (CleanupService::pass()): the pool is the seam
 * the service has for it, and an empty pass deletes nothing and logs nothing.
 */

/** The rate limit pool of CleanupService, reduced to a counter: the service prunes it once per pass. */
final class PruneCounter implements PruneableInterface
{
    public int $passes = 0;

    public function prune(): bool
    {
        ++$this->passes;

        return true;
    }
}

/**
 * The schema status of the container, with the questions counted: the gate
 * asks once per request, the cleanup check only when the gate left no answer.
 * A failure makes the answer throw, like a database that does not answer.
 */
final class SchemaStatusCounter implements SchemaStatus
{
    public int $calls = 0;

    public ?\Throwable $failure = null;

    public function __construct(
        private readonly SchemaStatus $inner,
    ) {
    }

    public function isCurrent(): bool
    {
        ++$this->calls;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->inner->isCurrent();
    }
}

/** What the worker processes of one scenario did: how many passes ran, how often they asked the schema, what they logged. */
final class CleanupWorkers
{
    public readonly PruneCounter $pool;
    public readonly SchemaStatusCounter $schema;
    public readonly TestHandler $log;

    public function __construct()
    {
        $this->pool = new PruneCounter();
        $this->schema = new SchemaStatusCounter(CleanupCadenceTestHelpers::service(SchemaStatus::class, SchemaStatus::class));
        $this->log = new TestHandler();
    }

    /** The number of passes that ran. */
    public function passes(): int
    {
        return $this->pool->passes;
    }

    /** The number of "cleanup failed" log lines. */
    public function failures(): int
    {
        $failures = array_filter(
            $this->log->getRecords(),
            static fn (LogRecord $record): bool => $record->message === 'cleanup failed' && $record->level === Level::Error,
        );

        return \count($failures);
    }
}

/**
 * A worker that handled no request yet answers one request, from the schema
 * gate to the cleanup decision: the gate (enabled) answers the route, the
 * kernel answers, and the terminate listener of kernel.terminate runs.
 * Returns whether the gate refused the request. The route decides, the path
 * does not.
 */
final class FreshWorker
{
    public static function answer(CleanupWorkers $workers, string $route, int $now): bool
    {
        $kernel = CleanupCadenceTestHelpers::service('http_kernel', HttpKernelInterface::class);
        $request = Request::create('/healthz');
        $request->attributes->set('_route', $route);
        ApiTestCase::mockTime(new DatePoint(sprintf('@%d', $now)));

        $refused = false;
        try {
            (new SchemaGateListener($workers->schema, true))(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        } catch (SchemaOutdated) {
            $refused = true;
        }

        $status = $refused ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK;
        CleanupCadenceTestHelpers::freshListener($workers)(new TerminateEvent($kernel, $request, new Response('', $status)));

        return $refused;
    }
}

final class CleanupCadenceTestHelpers
{
    public const NOW = 1_800_000_000;

    /** WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES=1, in seconds. */
    public const INTERVAL = 60;

    /**
     * A service of the test container. The lookup goes through a callable: the
     * Symfony rules of PHPStan would otherwise check the id against the
     * compiled container (tests/Unit/CleanupServiceTest.php).
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    public static function service(string $id, string $type): object
    {
        $get = ApiTestCase::serviceContainer()->get(...);
        $service = $get($id);
        if (! $service instanceof $type) {
            Assert::fail(sprintf('Expected a %s at the service "%s" of the test container, got %s.', $type, $id, get_debug_type($service)));
        }

        return $service;
    }


    /** The terminate listener as a worker gets it: no static property carries state over from an earlier request. */
    public static function freshListener(CleanupWorkers $workers): CleanupTerminateListener
    {
        $reflection = new ReflectionClass(CleanupTerminateListener::class);
        foreach (array_keys($reflection->getStaticProperties()) as $name) {
            $reflection->setStaticPropertyValue($name, null);
        }

        return new CleanupTerminateListener(
            new CleanupService(
                self::service(Store::class, Store::class),
                self::service(PhotoStorage::class, PhotoStorage::class),
                $workers->pool,
                self::service(Settings::class, Settings::class),
                new Logger('cleanup', [$workers->log]),
            ),
            self::service(CleanupSchedule::class, CleanupSchedule::class),
            $workers->schema,
            self::service(Settings::class, Settings::class),
            self::service(ClockInterface::class, ClockInterface::class),
        );
    }

    /** The time of the last run that the schedule remembers, or null when no pass was marked. */
    public static function lastRun(): ?int
    {
        return self::service(CleanupSchedule::class, CleanupSchedule::class)->lastRun();
    }
}

/** The table that tracks the migrations, as /setup/migrate fills it. */
final class MigrationTableHelpers
{
    public const VERSIONS = 'doctrine_migration_versions';

    /**
     * The names of the migration classes of src/Migrations, as the table stores them.
     *
     * @return list<string>
     */
    public static function migrations(): array
    {
        $files = glob(dirname(__DIR__, 2).'/src/Migrations/Version*.php');
        if ($files === false || $files === []) {
            Assert::fail('src/Migrations holds no migration class');
        }

        return array_map(static fn (string $file): string => basename($file, '.php'), $files);
    }

    /**
     * Creates the table with the given versions and no other: the schema is
     * current when they are exactly the migrations of src/Migrations.
     *
     * @param list<string> $versions
     */
    public static function track(array $versions): void
    {
        self::drop();
        $connection = ApiTestCase::secondConnection();
        $connection->executeStatement('CREATE TABLE '.self::VERSIONS.' (version VARCHAR(191) NOT NULL PRIMARY KEY)');

        foreach ($versions as $version) {
            $connection->insert(self::VERSIONS, ['version' => $version]);
        }
    }

    /** Drops the table when it exists. */
    public static function drop(): void
    {
        ApiTestCase::secondConnection()->executeStatement('DROP TABLE IF EXISTS '.self::VERSIONS);
    }
}

describe('cleanup cadence', function (): void {
    beforeEach(function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES' => 1]);
    });

    afterEach(function (): void {
        MigrationTableHelpers::drop();
    });

    it('runs one pass per interval, however many worker processes answer', function (): void {
        MigrationTableHelpers::track(MigrationTableHelpers::migrations());
        $workers = new CleanupWorkers();
        $now = CleanupCadenceTestHelpers::NOW;

        // Two workers answer at the same time: one pass.
        FreshWorker::answer($workers, 'healthz', $now);
        FreshWorker::answer($workers, 'healthz', $now);
        expect($workers->passes())->toBe(1);

        // One second before the interval passed: still one.
        FreshWorker::answer($workers, 'healthz', $now + CleanupCadenceTestHelpers::INTERVAL - 1);
        expect($workers->passes())->toBe(1);

        // The interval passed since the last run: one more pass, for both workers.
        FreshWorker::answer($workers, 'healthz', $now + CleanupCadenceTestHelpers::INTERVAL);
        FreshWorker::answer($workers, 'healthz', $now + CleanupCadenceTestHelpers::INTERVAL);
        expect($workers->passes())->toBe(2);

        // The gate asked the schema once per request; the cleanup check added no query.
        expect($workers->schema->calls)->toBe(5);
    });

    it('shares the schedule with the web shell and the setup endpoint, which the gate leaves alone', function (): void {
        MigrationTableHelpers::track(MigrationTableHelpers::migrations());
        $workers = new CleanupWorkers();
        $now = CleanupCadenceTestHelpers::NOW;

        // These requests carry no answer of the gate: the cleanup check asks the schema itself.
        FreshWorker::answer($workers, 'web_shell', $now);
        FreshWorker::answer($workers, 'setup_migrate', $now);
        expect($workers->passes())->toBe(1)
            ->and($workers->schema->calls)->toBe(2);

        // An API request in the same minute: the gate asked, the cleanup found the run of the web shell.
        FreshWorker::answer($workers, 'healthz', $now);
        expect($workers->passes())->toBe(1)
            ->and($workers->schema->calls)->toBe(3);
    });

    it('runs no pass while a migration is pending, and logs no failure', function (): void {
        // The tracking table names a migration that src/Migrations does not know: an outdated database.
        MigrationTableHelpers::track(['Version20250101000000']);
        $workers = new CleanupWorkers();
        $now = CleanupCadenceTestHelpers::NOW;

        expect(FreshWorker::answer($workers, 'healthz', $now))->toBeTrue() // 503 schema_outdated
            ->and(FreshWorker::answer($workers, 'web_shell', $now))->toBeFalse()
            ->and($workers->passes())->toBe(0)
            ->and($workers->failures())->toBe(0)
            ->and(CleanupCadenceTestHelpers::lastRun())->toBeNull();

        // The migration ran: the next response runs the pass.
        MigrationTableHelpers::drop();
        MigrationTableHelpers::track(MigrationTableHelpers::migrations());
        FreshWorker::answer($workers, 'web_shell', $now);
        expect($workers->passes())->toBe(1)
            ->and(CleanupCadenceTestHelpers::lastRun())->toBe($now);
    });

    it('runs no pass while the database does not answer, and logs nothing', function (): void {
        $workers = new CleanupWorkers();
        $workers->schema->failure = new \RuntimeException('Access denied for user');
        $now = CleanupCadenceTestHelpers::NOW;

        FreshWorker::answer($workers, 'web_shell', $now);
        FreshWorker::answer($workers, 'setup_migrate', $now);

        expect($workers->passes())->toBe(0)
            ->and($workers->log->hasErrorRecords())->toBeFalse();
    });

    it('logs no "cleanup failed" after every response of a database that is not migrated yet', function (): void {
        // A fresh database, as the smoke test found it: no tracking table, no item_transfers, no rate_buckets.
        $connection = ApiTestCase::secondConnection();
        $connection->executeStatement('DROP TABLE item_transfers');
        $connection->executeStatement('DROP TABLE rate_buckets');
        try {
            $workers = new CleanupWorkers();
            $now = CleanupCadenceTestHelpers::NOW;

            FreshWorker::answer($workers, 'healthz', $now); // refused by the gate
            FreshWorker::answer($workers, 'web_shell', $now);
            FreshWorker::answer($workers, 'setup_migrate', $now);

            expect($workers->failures())->toBe(0)
                ->and($workers->passes())->toBe(0);
        } finally {
            ApiTestCase::applySchema();
        }
    });

    it('counts a failed pass as a run: the next attempt waits for the interval', function (): void {
        MigrationTableHelpers::track(MigrationTableHelpers::migrations());
        $connection = ApiTestCase::secondConnection();
        $connection->executeStatement('DROP TABLE item_transfers');
        try {
            $workers = new CleanupWorkers();
            $now = CleanupCadenceTestHelpers::NOW;

            FreshWorker::answer($workers, 'healthz', $now);
            FreshWorker::answer($workers, 'healthz', $now);
            FreshWorker::answer($workers, 'healthz', $now + CleanupCadenceTestHelpers::INTERVAL - 1);
            expect($workers->failures())->toBe(1);

            FreshWorker::answer($workers, 'healthz', $now + CleanupCadenceTestHelpers::INTERVAL);
            expect($workers->failures())->toBe(2)
                ->and(CleanupCadenceTestHelpers::lastRun())->toBe($now + CleanupCadenceTestHelpers::INTERVAL);
        } finally {
            ApiTestCase::applySchema();
        }
    });
});
