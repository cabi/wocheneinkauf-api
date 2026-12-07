<?php

declare(strict_types=1);

namespace App\Setup;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigrationsRepository;
use Doctrine\Migrations\MigratorConfiguration;

/**
 * Runs the migrations of src/Migrations on a connection (plan decision 14), without
 * the console: Doctrine's own migrator does the work and records the versions it ran.
 */
final class MigrationService
{
    private const MIGRATIONS_NAMESPACE = 'App\Migrations';

    private function __construct(
        private readonly DependencyFactory $migrations,
    ) {
    }

    public static function forConnection(Connection $connection): self
    {
        $configuration = new Configuration();
        $configuration->addMigrationsDirectory(self::MIGRATIONS_NAMESPACE, dirname(__DIR__).'/Migrations');

        $factory = DependencyFactory::fromConnection(
            new ExistingConfiguration($configuration),
            new ExistingConnection($connection),
        );
        $repository = new ShortNameMigrationsRepository($factory->getMigrationRepository());
        // Reading a dependency freezes the factory; unfreeze() allows the swap.
        $factory->unfreeze();
        $factory->setService(MigrationsRepository::class, $repository);

        return new self($factory);
    }

    /** Runs the pending migrations and returns how many ran. */
    public function run(): int
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();

        $plan = $this->migrations->getMigrationPlanCalculator()->getPlanUntilVersion(
            $this->migrations->getVersionAliasResolver()->resolveVersionAlias('latest'),
        );

        try {
            $this->migrations->getMigrator()->migrate($plan, new MigratorConfiguration());
        } catch (\Throwable $failure) {
            throw new MigrationFailed(sprintf('Migration failed: %s', $failure->getMessage()), 0, $failure);
        }

        return $plan->count();
    }

    public function pending(): int
    {
        return $this->migrations->getMigrationStatusCalculator()->getNewMigrations()->count();
    }

    public function isCurrent(): bool
    {
        return $this->pending() === 0;
    }
}
