<?php

declare(strict_types=1);

namespace App\Events;

use Doctrine\DBAL\Connection;

/** Reads the revision of the list row a long poll waits on. */
final readonly class RevisionReader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** The list's current revision, or null when the list row is gone. */
    public function read(int $listId): ?int
    {
        // No row gives false; a BIGINT comes back as an int or as a numeric string.
        $revision = $this->connection->fetchOne('SELECT revision FROM lists WHERE id = ?', [$listId]);

        if (\is_int($revision) || \is_string($revision)) {
            return (int) $revision;
        }

        return null;
    }
}
