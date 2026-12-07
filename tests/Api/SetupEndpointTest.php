<?php

declare(strict_types=1);

use App\Exception\SchemaOutdated;
use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/*
 * Tests for the setup endpoint POST {prefix}/setup/migrate, an addition of the
 * PHP port without Python counterpart (docs/01-spec.md, "Portability"): the
 * Python app migrates its SQLite file when it starts, the PHP port runs
 * Doctrine migrations through this endpoint.
 *
 * Contract:
 *
 * - The endpoint exists only when WOCHENEINKAUF_SETUP_TOKEN is not empty.
 *   Without a token it answers 404 {"detail": "Not Found"}.
 * - A body {"token": "..."} with the wrong token, without a token or with a
 *   body that is not a JSON object answers 401 {"detail": "unauthorized"}.
 * - The right token runs the pending migrations: 200 {"ok": true, "migrations":
 *   N}, N being the number of migrations that ran.
 * - A failing migration answers 500 {"detail": "migration failed"}.
 * - Every response carries Cache-Control: no-store. The endpoint is not rate
 *   limited.
 *
 * The tests run against the harness database: ApiTestCase::setUp() applies
 * tests/Support/schema.sql before every test. The success case drops every
 * table first, so that all migrations run. The failure case keeps the schema
 * of the harness: src/Migrations/Version20261207000000.php creates the tables
 * without IF NOT EXISTS and fails on tables that exist. Each case restores the
 * harness schema in a finally block.
 */

final class SetupEndpointTestHelpers
{
    public const TOKEN = 'setup-secret';
    public const PATH = '/setup/migrate';
    public const VERSIONS = 'doctrine_migration_versions';

    private const TABLES = "SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME";

    /** Configures the endpoint with the given token; null leaves the token unset. */
    public static function enable(?string $token = self::TOKEN): void
    {
        if ($token !== null) {
            ApiTestCase::withEnv(['WOCHENEINKAUF_SETUP_TOKEN' => $token]);
        }
    }

    /**
     * POSTs the given JSON object to the endpoint of the default prefix.
     *
     * @param array<string, mixed> $json
     */
    public static function migrate(array $json): ApiResponse
    {
        return ApiTestCase::request('POST', self::PATH, ['json' => $json]);
    }

    /** POSTs the given body as application/json to the endpoint of the default prefix. */
    public static function migrateRaw(string $body): ApiResponse
    {
        return ApiTestCase::request('POST', self::PATH, [
            'raw' => $body,
            'headers' => ['Content-Type' => 'application/json'],
        ]);
    }

    /**
     * The migration classes of src/Migrations, one executed row each.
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
     * The base tables of the harness database.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $tables = [];
        foreach (ApiTestCase::secondConnection()->fetchFirstColumn(self::TABLES) as $table) {
            ApiTestCase::assertIsString($table);
            $tables[] = $table;
        }

        return $tables;
    }

    /** Drops every table of the harness database, Doctrine's tracking table included. */
    public static function dropAllTables(): void
    {
        $connection = ApiTestCase::secondConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach (self::tables() as $table) {
                $connection->executeStatement('DROP TABLE IF EXISTS `'.$table.'`');
            }
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** Restores the harness database after a migration ran on it. */
    public static function restoreHarness(): void
    {
        ApiTestCase::secondConnection()->executeStatement('DROP TABLE IF EXISTS '.self::VERSIONS);
        ApiTestCase::applySchema();
    }
}

describe('setup endpoint', function (): void {
    it('does not exist when no setup token is configured', function (): void {
        $response = SetupEndpointTestHelpers::migrate(['token' => 'any']);

        ApiTestCase::assertStatusCode($response, 404);
        ApiTestCase::assertDetail($response, 'Not Found');
        expect($response->headers['cache-control'] ?? null)->toBe('no-store');
    });

    it('rejects a wrong token with 401 unauthorized', function (): void {
        SetupEndpointTestHelpers::enable();

        $response = SetupEndpointTestHelpers::migrate(['token' => 'wrong']);

        ApiTestCase::assertStatusCode($response, 401);
        ApiTestCase::assertDetail($response, 'unauthorized');
        expect($response->headers['cache-control'] ?? null)->toBe('no-store');
    });

    it('rejects a missing token and a body that is not a JSON object with a token', function (): void {
        SetupEndpointTestHelpers::enable();

        $responses = [
            SetupEndpointTestHelpers::migrate([]),
            SetupEndpointTestHelpers::migrateRaw(''),
            SetupEndpointTestHelpers::migrateRaw('not json'),
            SetupEndpointTestHelpers::migrateRaw('"'.SetupEndpointTestHelpers::TOKEN.'"'),
            SetupEndpointTestHelpers::migrateRaw('{"token": 123}'),
        ];

        foreach ($responses as $response) {
            ApiTestCase::assertStatusCode($response, 401);
            ApiTestCase::assertDetail($response, 'unauthorized');
            expect($response->headers['cache-control'] ?? null)->toBe('no-store');
        }
    });

    it('runs every pending migration and reports how many ran', function (): void {
        SetupEndpointTestHelpers::enable();

        try {
            SetupEndpointTestHelpers::dropAllTables();

            $response = SetupEndpointTestHelpers::migrate(['token' => SetupEndpointTestHelpers::TOKEN]);

            ApiTestCase::assertStatusCode($response, 200);
            expect($response->json)->toBe(['ok' => true, 'migrations' => count(SetupEndpointTestHelpers::migrations())])
                ->and($response->headers['cache-control'] ?? null)->toBe('no-store')
                ->and(SetupEndpointTestHelpers::tables())->toContain('lists', 'items', 'photos', 'item_transfers', 'bundles', SetupEndpointTestHelpers::VERSIONS);

            // nothing is pending any more
            $again = SetupEndpointTestHelpers::migrate(['token' => SetupEndpointTestHelpers::TOKEN]);

            ApiTestCase::assertStatusCode($again, 200);
            expect($again->json)->toBe(['ok' => true, 'migrations' => 0]);
        } finally {
            SetupEndpointTestHelpers::restoreHarness();
        }
    });

    it('reports a failed migration with 500 migration failed', function (): void {
        SetupEndpointTestHelpers::enable();

        try {
            // The harness schema is applied; the first migration fails on the existing tables.
            $response = SetupEndpointTestHelpers::migrate(['token' => SetupEndpointTestHelpers::TOKEN]);

            ApiTestCase::assertStatusCode($response, 500);
            ApiTestCase::assertDetail($response, 'migration failed');
            expect($response->headers['cache-control'] ?? null)->toBe('no-store');
        } finally {
            SetupEndpointTestHelpers::restoreHarness();
        }
    });

    it('answers 503 schema_outdated with Cache-Control no-store while the schema is outdated', function (): void {
        // The gate is switched off in the test environment (services.yaml), so the
        // exception is handed to the error listener the way the kernel hands it over.
        $kernel = ApiTestCase::bootTestKernel();
        $dispatcher = ApiTestCase::serviceContainer()->get('event_dispatcher');
        $event = new ExceptionEvent($kernel, Request::create('/healthz'), HttpKernelInterface::MAIN_REQUEST, new SchemaOutdated());

        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);
        $response = $event->getResponse();

        expect($response)->not->toBeNull()
            ->and($response?->getStatusCode())->toBe(503)
            ->and($response?->getContent())->toBe('{"detail":"schema_outdated"}')
            ->and($response?->headers->get('Cache-Control'))->toBe('no-store');
    });

    it('moves with the API prefix', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);
        SetupEndpointTestHelpers::enable();

        $response = SetupEndpointTestHelpers::migrate(['token' => 'wrong']);
        ApiTestCase::assertStatusCode($response, 404);
        ApiTestCase::assertDetail($response, 'Not Found');
    });
});
