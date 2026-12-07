<?php

declare(strict_types=1);

namespace App\Exception;

/** The database schema is not at the migrations' version (PHP only). */
final class SchemaOutdated extends ApiException
{
    public function __construct()
    {
        parent::__construct(503, 'schema_outdated');
    }
}
