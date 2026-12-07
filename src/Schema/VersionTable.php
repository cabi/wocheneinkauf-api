<?php

declare(strict_types=1);

namespace App\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;

/**
 * Compares the rows of the tracking table doctrine_migration_versions with the
 * migration classes of src/Migrations. One SELECT per call, without the
 * migration machinery of Doctrine, because the schema gate asks on every API
 * request. A database without the tracking table (a fresh one) is not current.
 */
final readonly class VersionTable implements SchemaStatus
{
    private const TABLE = 'doctrine_migration_versions';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function isCurrent(): bool
    {
        $executed = $this->executedVersions();

        foreach ($this->availableVersions() as $version) {
            if (! \in_array($version, $executed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The console command stores the class name (App\Migrations\Version...),
     * App\Setup\MigrationService the short name. The comparison uses the short
     * name, so both ways of migrating satisfy the gate.
     *
     * @return list<string>
     */
    private function executedVersions(): array
    {
        try {
            $rows = $this->connection->fetchFirstColumn('SELECT version FROM '.self::TABLE);
        } catch (TableNotFoundException) {
            return [];
        }

        $versions = [];
        foreach ($rows as $row) {
            if (\is_string($row)) {
                $versions[] = basename(str_replace('\\', '/', $row));
            }
        }

        return $versions;
    }

    /**
     * The migration classes, named like the tracking table names them: by
     * their short class name (see App\Setup\MigrationService).
     *
     * @return list<string>
     */
    private function availableVersions(): array
    {
        $files = glob(\dirname(__DIR__).'/Migrations/Version*.php');
        if ($files === false) {
            return [];
        }

        $versions = [];
        foreach ($files as $file) {
            $versions[] = basename($file, '.php');
        }

        return $versions;
    }
}
