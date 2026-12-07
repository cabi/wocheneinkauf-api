<?php

declare(strict_types=1);

use App\Exception\SchemaOutdated;
use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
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
 *   body that is not a JSON object answers 401 {"detail": "unauthorized"} and is logged as a warning,
 *   without the token and the address.
 * - The right token runs the pending migrations: 200 {"ok": true, "migrations":
 *   N}, N being the number of migrations that ran.
 * - A failing migration answers 500 {"detail": "migration failed"}.
 * - Every response carries Cache-Control: no-store.
 * - A wrong token counts in the not_found rate limit (WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE,
 *   30 per client and minute): the 31st try in a minute answers 429 rate_limited.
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

    /**
     * The warning records of the test log handler: monolog.handler.main is a
     * TestHandler (config/packages/monolog.yaml, when@test).
     *
     * The lookup goes through a callable and a parameter of type object, as
     * tests/Unit/CleanupServiceTest.php does it: the Symfony rules of PHPStan read
     * the dev container, where the service is private and a StreamHandler.
     *
     * @return list<LogRecord>
     */
    public static function warningRecords(): array
    {
        $get = ApiTestCase::serviceContainer()->get(...);

        return self::warningsOf($get('monolog.handler.main'));
    }

    /**
     * @return list<LogRecord>
     */
    private static function warningsOf(object $handler): array
    {
        if (! $handler instanceof TestHandler) {
            ApiTestCase::fail(sprintf('monolog.handler.main is %s, expected %s (config/packages/monolog.yaml, when@test).', get_debug_type($handler), TestHandler::class));
        }

        return array_values(array_filter(
            $handler->getRecords(),
            static fn (LogRecord $record): bool => $record->level === Level::Warning,
        ));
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

    it('logs a wrong token as a warning, without the token or the address', function (): void {
        SetupEndpointTestHelpers::enable();

        ApiTestCase::assertStatusCode(SetupEndpointTestHelpers::migrate(['token' => 'wrong-guess']), 401);

        $warnings = SetupEndpointTestHelpers::warningRecords();
        expect($warnings)->toHaveCount(1)
            ->and($warnings[0]->message)->toBe('setup: migration request with a wrong token')
            ->and(json_encode($warnings[0]))->not->toContain('wrong-guess')
            ->and(json_encode($warnings[0]))->not->toContain('127.0.0.1');

        // The right token adds no such record. Every request boots a fresh kernel, so the
        // handler holds the records of this request alone; its migrations fail on the harness
        // schema, which is an error record.
        SetupEndpointTestHelpers::migrate(['token' => SetupEndpointTestHelpers::TOKEN]);

        expect(SetupEndpointTestHelpers::warningRecords())->toBe([]);
    });

    it('counts wrong tokens in the not_found rate limit and lets the right token through under the limit', function (): void {
        SetupEndpointTestHelpers::enable();
        ApiTestCase::mockTime('2022-01-01 12:00:00');

        try {
            // The migrations are applied here, so the right token below has nothing left to run.
            SetupEndpointTestHelpers::dropAllTables();
            ApiTestCase::assertStatusCode(SetupEndpointTestHelpers::migrate(['token' => SetupEndpointTestHelpers::TOKEN]), 200);

            // WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE is 30 in .env. The right token is not
            // counted: after 29 wrong ones it still answers 200, and the 30th wrong one is the last allowed.
            for ($try = 0; $try < 29; ++$try) {
                ApiTestCase::assertStatusCode(SetupEndpointTestHelpers::migrate(['token' => 'wrong']), 401);
            }

            $response = SetupEndpointTestHelpers::migrate(['token' => SetupEndpointTestHelpers::TOKEN]);
            ApiTestCase::assertStatusCode($response, 200);

            // The 30th wrong token is the last one allowed, the 31st is refused.
            ApiTestCase::assertStatusCode(SetupEndpointTestHelpers::migrate(['token' => 'wrong']), 401);

            $limited = SetupEndpointTestHelpers::migrate(['token' => 'wrong']);
            ApiTestCase::assertStatusCode($limited, 429);
            ApiTestCase::assertDetail($limited, 'rate_limited');
            expect($limited->headers['retry-after'] ?? null)->toMatch('/^[1-9][0-9]*$/');
        } finally {
            SetupEndpointTestHelpers::restoreHarness();
        }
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
