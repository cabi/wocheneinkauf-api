<?php

declare(strict_types=1);

use App\Exception\SchemaOutdated;
use App\Http\SchemaGateListener;
use App\Schema\SchemaStatus;
use App\Schema\VersionTable;
use App\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
/*
 * Tests for the schema gate, an addition of the PHP port: the Python app
 * migrates its SQLite file when it starts, the PHP port runs Doctrine
 * migrations on request (docs/01-spec.md, "Portability"). While a migration is
 * pending, the gate answers API requests with 503 {"detail": "schema_outdated"}.
 * The web shell and the setup endpoint stay reachable, so that the migrations
 * can be run.
 *
 * The listener tests use a stubbed status. The last block runs the status of
 * the harness database, App\Schema\VersionTable, against the real tables.
 *
 * Contract:
 *
 * - App\Http\SchemaGateListener(status: App\Schema\SchemaStatus, enabled: bool)
 *   throws App\Exception\SchemaOutdated when the status is not current and the
 *   request was routed to an API route. Routes named "web_*" and the route
 *   "setup_migrate" are exempt and do not consult the status at all.
 * - App\Schema\SchemaStatus::isCurrent(): bool is true when the tracking table
 *   doctrine_migration_versions holds a row for every migration class of
 *   src/Migrations. A database without the tracking table is not current;
 *   the check does not throw.
 * - App\Schema\VersionTable(connection: Connection) is the check of the
 *   harness database, the same check the application uses.
 */

/** A status with a fixed answer that counts how often it was asked. */
final class SchemaGateStub implements SchemaStatus
{
    public int $calls = 0;

    public function __construct(
        private readonly bool $current,
    ) {
    }

    public function isCurrent(): bool
    {
        ++$this->calls;

        return $this->current;
    }
}

final class SchemaGateTestHelpers
{
    public const VERSIONS = 'doctrine_migration_versions';

    /** A request routed to the given route, on its way to the controller. */
    public static function requestEvent(string $route, string $path): RequestEvent
    {
        $request = Request::create($path);
        $request->attributes->set('_route', $route);
        // The kernel of the test container only gives the event its type: the
        // gate must answer before any controller runs.
        $kernel = ApiTestCase::serviceContainer()->get('http_kernel');
        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    /** The gate over the given status, switched on as in the application. */
    public static function gate(SchemaStatus $status): SchemaGateListener
    {
        return new SchemaGateListener($status, true);
    }

    /** The gate over the given status, switched off as in the test environment. */
    public static function disabledGate(SchemaStatus $status): SchemaGateListener
    {
        return new SchemaGateListener($status, false);
    }

    /** The schema status of the harness database. */
    public static function versionTable(): VersionTable
    {
        return new VersionTable(ApiTestCase::secondConnection());
    }

    /**
     * The migration classes of src/Migrations, named like the tracking table
     * names them.
     *
     * @return list<string>
     */
    public static function migrations(): array
    {
        $files = glob(dirname(__DIR__, 2).'/src/Migrations/Version*.php');
        if ($files === false || $files === []) {
            \PHPUnit\Framework\Assert::fail('src/Migrations holds no migration class');
        }

        $versions = [];
        foreach ($files as $file) {
            $versions[] = basename($file, '.php');
        }

        return $versions;
    }

    /**
     * Creates the tracking table with the given versions and no other.
     *
     * @param list<string> $versions
     */
    public static function trackVersions(array $versions): void
    {
        $connection = ApiTestCase::secondConnection();
        $connection->executeStatement('CREATE TABLE '.self::VERSIONS.' (version VARCHAR(191) NOT NULL PRIMARY KEY)');

        foreach ($versions as $version) {
            $connection->insert(self::VERSIONS, ['version' => $version]);
        }
    }

    /** Drops the tracking table when it exists. */
    public static function dropVersionsTable(): void
    {
        ApiTestCase::secondConnection()->executeStatement('DROP TABLE IF EXISTS '.self::VERSIONS);
    }
}

describe('SchemaGateListener', function (): void {
    it('answers an API route with SchemaOutdated when the schema is not current', function (): void {
        $event = SchemaGateTestHelpers::requestEvent('healthz', '/healthz');

        expect(fn () => SchemaGateTestHelpers::gate(new SchemaGateStub(false))($event))->toThrow(SchemaOutdated::class);
    });

    it('lets an API route pass when the schema is current', function (): void {
        $event = SchemaGateTestHelpers::requestEvent('lists', '/lists');

        SchemaGateTestHelpers::gate(new SchemaGateStub(true))($event);

        expect($event->getResponse())->toBeNull();
    });
    it('leaves a request alone that an earlier listener already answered', function (): void {
        $status = new SchemaGateStub(false);
        $event = SchemaGateTestHelpers::requestEvent('healthz', '/healthz');
        $event->setResponse(new Response());

        SchemaGateTestHelpers::gate($status)($event);

        expect($status->calls)->toBe(0);
    });
    it('does not consult the schema when the gate is switched off', function (): void {
        $status = new SchemaGateStub(false);

        SchemaGateTestHelpers::disabledGate($status)(SchemaGateTestHelpers::requestEvent('healthz', '/healthz'));

        expect($status->calls)->toBe(0);
    });

    it('does not gate the route "%s"', function (string $route, string $path): void {
        $status = new SchemaGateStub(false);

        SchemaGateTestHelpers::gate($status)(SchemaGateTestHelpers::requestEvent($route, $path));

        expect($status->calls)->toBe(0);
    })->with([
        'web shell' => ['web_shell', '/'],
        'web asset' => ['web_asset', '/assets/main-12345678.js'],
        'setup endpoint' => ['setup_migrate', '/setup/migrate'],
    ]);
});

describe('VersionTable', function (): void {
    afterEach(function (): void {
        SchemaGateTestHelpers::dropVersionsTable();
    });
    it('is not current on a database without the tracking table', function (): void {
        SchemaGateTestHelpers::dropVersionsTable();

        expect(SchemaGateTestHelpers::versionTable()->isCurrent())->toBeFalse();
    });

    it('is current when the tracking table holds every migration of src/Migrations', function (): void {
        SchemaGateTestHelpers::dropVersionsTable();
        SchemaGateTestHelpers::trackVersions(SchemaGateTestHelpers::migrations());

        expect(SchemaGateTestHelpers::versionTable()->isCurrent())->toBeTrue();
    });
    it('accepts versions stored with their namespace, as the console command does', function (): void {
        SchemaGateTestHelpers::dropVersionsTable();
        $namespaced = array_map(static fn (string $version): string => 'App\\Migrations\\'.$version, SchemaGateTestHelpers::migrations());
        SchemaGateTestHelpers::trackVersions($namespaced);

        expect(SchemaGateTestHelpers::versionTable()->isCurrent())->toBeTrue();
    });

    it('is not current when a migration is missing from the tracking table', function (): void {
        SchemaGateTestHelpers::dropVersionsTable();
        $migrations = SchemaGateTestHelpers::migrations();
        SchemaGateTestHelpers::trackVersions(array_slice($migrations, 1));

        expect(SchemaGateTestHelpers::versionTable()->isCurrent())->toBeFalse();
    });
});
