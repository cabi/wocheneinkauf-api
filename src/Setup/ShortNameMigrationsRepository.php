<?php

declare(strict_types=1);

namespace App\Setup;

use Doctrine\Migrations\Metadata\AvailableMigration;
use Doctrine\Migrations\Metadata\AvailableMigrationsSet;
use Doctrine\Migrations\Exception\MigrationClassNotFound;
use Doctrine\Migrations\MigrationsRepository;
use Doctrine\Migrations\Version\Version;

/**
 * Tracks migrations under their class name: "Version20261207000000", not
 * "App\Migrations\Version20261207000000".
 *
 * The short name is the file name, and it stays the same when the namespace
 * changes.
 */
final readonly class ShortNameMigrationsRepository implements MigrationsRepository
{
    /** @var array<string, AvailableMigration> */
    private array $migrations;

    public function __construct(MigrationsRepository $repository)
    {
        $migrations = [];
        foreach ($repository->getMigrations()->getItems() as $migration) {
            $name = (new \ReflectionClass($migration->getMigration()))->getShortName();
            $migrations[$name] = new AvailableMigration(new Version($name), $migration->getMigration());
        }

        $this->migrations = $migrations;
    }

    public function hasMigration(string $version): bool
    {
        return isset($this->migrations[$version]);
    }

    public function getMigration(Version $version): AvailableMigration
    {
        return $this->migrations[(string) $version]
            ?? throw MigrationClassNotFound::new((string) $version);
    }

    public function getMigrations(): AvailableMigrationsSet
    {
        return new AvailableMigrationsSet(array_values($this->migrations));
    }
}
