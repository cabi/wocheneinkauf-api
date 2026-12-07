<?php

declare(strict_types=1);

namespace App\Store;

/** Port of `store.ListRow` (app/store.py): one row of the lists table. */
final readonly class ListRow
{
    public function __construct(
        public int $id,
        public string $name,
        public int $revision,
        public int $createdAt,
        public int $lastAccessAt,
    ) {
    }
}
