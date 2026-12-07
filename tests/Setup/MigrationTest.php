<?php

declare(strict_types=1);

use App\Setup\MigrationService;
use App\Tests\ApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Assert;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;

/*
 * Ports of the schema tests of tests/test_store.py (wocheneinkauf-api-docker):
 *
 * - test_init_is_idempotent (test_store.py:44)
 * - test_backup_before_migration (test_store.py:713)
 * - test_rev_migration_keeps_items (test_store.py:774)
 *
 * The Python store applies its hard-coded MIGRATIONS list to a SQLite file and
 * copies the file before the first migration. The PHP port runs Doctrine
 * migrations instead (plan decision 14, section 3.6): the migration classes
 * live in src/Migrations (config/packages/doctrine_migrations.yaml). The
 * backup mechanics have no counterpart, so these tests are not ported:
 * test_fresh_database_gets_no_backup, test_existing_backup_file_stops_start_without_migrating
 * and test_schema_version_error_stops_start_without_migrating (test_store.py:733,
 * 737, 750). test_init_names_an_unwritable_data_directory (test_store.py:688) is
 * replaced by the setup endpoint failing with a clear error.
 *
 * Contract of the PHP port, implemented in phase 3:
 *
 * - App\Setup\MigrationService::forConnection(Connection $connection): self
 *   builds Doctrine's migrator from the project's migration configuration for
 *   the given DBAL connection (Doctrine\Migrations\DependencyFactory::fromConnection()
 *   with the configuration of the migrations bundle).
 * - run(): int executes every pending migration in order and returns how many
 *   it executed. When a migration fails, run() throws App\Setup\MigrationFailed
 *   (extends RuntimeException), and the tracking table does not claim the
 *   failed version.
 * - pending(): int is the number of not-yet-executed migrations.
 * - isCurrent(): bool is pending() === 0.
 *
 * The tests use their own empty database, wek_tests_migration, opened with a
 * plain DBAL connection. Its parameters come from DATABASE_URL of the test
 * run, the variable tests/ApiTestCase.php opens its connections with, with
 * the database name replaced. The ddev post-start hook
 * (.ddev/config.test-database.yaml) creates and grants that database to the
 * ddev user on every start; CI connects as root, and the database service of
 * .github/workflows/build.yml creates it. Without the hook run:
 *
 *   ddev mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS wek_tests_migration; GRANT ALL PRIVILEGES ON wek_tests_migration.* TO 'db'@'%';"
 *
 * beforeEach() drops every table of that database. The schema the API tests run
 * against (tests/Support/schema.sql on the harness database, reachable through
 * ApiTestCase::secondConnection()) is the reference for the migrated schema.
 *
 * Expected state: red, because App\Setup\MigrationService does not exist yet.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class MigrationTestHelpers
{
    public const DATABASE = 'wek_tests_migration';

    /** For a run without DATABASE_URL at all: the user, password and host of the ddev setup. */
    private const FALLBACK_DATABASE_URL = 'mysql://db:db@db:3306/wek_tests_migration?serverVersion=10.11.19-MariaDB&charset=utf8mb4';

    public const CREATE_DATABASE = 'ddev mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS wek_tests_migration; GRANT ALL PRIVILEGES ON wek_tests_migration.* TO \'db\'@\'%\';"';

    private static ?Connection $connection = null;

    /** The DBAL connection to the test database, opened on first use. */
    public static function connection(): Connection
    {
        if (self::$connection === null) {
            self::$connection = DriverManager::getConnection(self::databaseParams());
        }
        return self::$connection;
    }

    /**
     * The parameters of the test database: those of DATABASE_URL with the
     * database name replaced. DATABASE_URL is read the way tests/ApiTestCase.php
     * reads it, in $_ENV first and $_SERVER second.
     *
     * @phpstan-import-type Params from \Doctrine\DBAL\DriverManager
     *
     * @phpstan-return Params
     */
    private static function databaseParams(): array
    {
        $url = $_ENV['DATABASE_URL'] ?? $_SERVER['DATABASE_URL'] ?? null;
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse(is_string($url) && $url !== '' ? $url : self::FALLBACK_DATABASE_URL);
        $params['dbname'] = self::DATABASE;

        return $params;
    }

    /** Closes the connection to the test database. */
    public static function close(): void
    {
        self::$connection?->close();
        self::$connection = null;
    }

    /** The migration service of the test database. */
    public static function service(): MigrationService
    {
        if (!class_exists(MigrationService::class)) {
            Assert::fail('The class '.MigrationService::class.' does not exist yet');
        }

        return MigrationService::forConnection(self::connection());
    }

    /** Runs the pending migrations on the test database and returns how many run() executed. */
    public static function run(): int
    {
        return self::service()->run();
    }

    /** The number of migrations that are not executed yet on the test database. */
    public static function pending(): int
    {
        return self::service()->pending();
    }

    /** Whether the test database has every migration executed. */
    public static function isCurrent(): bool
    {
        return self::service()->isCurrent();
    }

    /** Drops every table of the test database, so that each test starts with an empty schema. */
    public static function dropTables(): void
    {
        $connection = self::connection();
        try {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        } catch (\Throwable $e) {
            Assert::fail(sprintf('Cannot open the database %s (%s). Create it with: %s', self::DATABASE, $e->getMessage(), self::CREATE_DATABASE));
        }

        try {
            foreach (self::tables($connection) as $table) {
                $connection->executeStatement('DROP TABLE IF EXISTS `'.$table.'`');
            }
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * The base tables of the database a connection is open on.
     *
     * @return array<int, string>
     */
    public static function tables(Connection $connection): array
    {
        $tables = [];
        $rows = $connection->fetchFirstColumn(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
        );
        foreach ($rows as $table) {
            ApiTestCase::assertIsString($table);
            $tables[] = $table;
        }

        return $tables;
    }

    /**
     * The "table.column" pairs of the database a connection is open on, without the given tables.
     *
     * @param array<int, string> $ignoredTables
     *
     * @return array<int, string>
     */
    public static function columns(Connection $connection, array $ignoredTables): array
    {
        $sql = "SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()";
        // DBAL wants the parameters as a list (values only)
        $params = array_values($ignoredTables);
        if ($ignoredTables !== []) {
            $sql .= ' AND TABLE_NAME NOT IN ('.implode(', ', array_fill(0, count($ignoredTables), '?')).')';
        }

        $columns = [];
        foreach ($connection->fetchFirstColumn($sql, $params) as $column) {
            ApiTestCase::assertIsString($column);
            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * The versions the Doctrine tracking table holds.
     *
     * @return array<int, string>
     */
    public static function trackedVersions(): array
    {
        $versions = [];
        $rows = self::connection()->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
        foreach ($rows as $version) {
            ApiTestCase::assertIsString($version);
            $versions[] = $version;
        }

        return $versions;
    }

    /**
     * The tables tests/Support/schema.sql creates: the schema the API tests run against.
     *
     * @return array<int, string>
     */
    public static function schemaTables(): array
    {
        $sql = file_get_contents(dirname(__DIR__).'/Support/schema.sql');
        ApiTestCase::assertIsString($sql);

        $count = preg_match_all('/^CREATE TABLE IF NOT EXISTS (\w+) \(/m', $sql, $matches);
        if ($count === false || $count === 0) {
            Assert::fail('tests/Support/schema.sql names no CREATE TABLE');
        }

        return $matches[1];
    }

    /**
     * The migration classes of src/Migrations (empty until phase 3 adds them).
     *
     * @return array<int, string>
     */
    public static function migrationFiles(): array
    {
        $files = glob(dirname(__DIR__, 2).'/src/Migrations/Version*.php');

        return $files === false ? [] : $files;
    }
}

beforeEach(function (): void {
    MigrationTestHelpers::dropTables();
});

afterEach(function (): void {
    MigrationTestHelpers::close();
});

describe('test_store.py', function (): void {
    it('test_init_is_idempotent — run() executes every pending migration once, creates the schema and reports nothing pending afterwards', function (): void {
        $executed = MigrationTestHelpers::run();
        expect($executed)->toBeGreaterThan(0);

        // one execution per migration class
        $files = MigrationTestHelpers::migrationFiles();
        if ($files !== []) {
            expect($executed)->toBe(count($files));
        }

        expect(MigrationTestHelpers::run())->toBe(0)
            ->and(MigrationTestHelpers::pending())->toBe(0)
            ->and(MigrationTestHelpers::isCurrent())->toBeTrue();
        $tables = MigrationTestHelpers::tables(MigrationTestHelpers::connection());
        foreach (MigrationTestHelpers::schemaTables() as $table) {
            expect($tables)->toContain($table);
        }
    });

    it('test_backup_before_migration — the tracking table holds one row per executed migration, and a current database is not migrated again', function (): void {
        $executed = MigrationTestHelpers::run();
        expect($executed)->toBeGreaterThan(0);

        $versions = MigrationTestHelpers::trackedVersions();
        expect($versions)->toHaveCount($executed);

        // one row per migration class
        $files = MigrationTestHelpers::migrationFiles();
        if ($files !== []) {
            expect($versions)->toEqualCanonicalizing(array_map(static fn (string $file): string => basename($file, '.php'), $files));
        }

        expect(MigrationTestHelpers::run())->toBe(0);
        expect(MigrationTestHelpers::trackedVersions())->toBe($versions);
    });

    it('test_rev_migration_keeps_items — the migrated schema is the schema the tests run against', function (): void {
        MigrationTestHelpers::run();

        // Doctrine's tracking table and tables of the harness database that schema.sql does not create (cache pools) are not part of the schema.
        $reference = ApiTestCase::secondConnection();
        $ignored = array_merge(['doctrine_migration_versions'], array_diff(MigrationTestHelpers::tables($reference), MigrationTestHelpers::schemaTables()));

        expect(MigrationTestHelpers::columns(MigrationTestHelpers::connection(), $ignored))
            ->toEqualCanonicalizing(MigrationTestHelpers::columns($reference, $ignored));
    });
});
