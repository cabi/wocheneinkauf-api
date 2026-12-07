<?php

declare(strict_types=1);

namespace App\Schema;

/**
 * Whether the database schema is current, so that requests can be refused
 * while a migration is pending (docs/01-spec.md, "Portability").
 */
interface SchemaStatus
{
    public function isCurrent(): bool;
}
