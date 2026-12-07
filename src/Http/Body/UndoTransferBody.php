<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/** The body of POST /items/{item_id}/transfer/undo (Python's `UndoTransferIn`). */
final readonly class UndoTransferBody extends JsonBody
{
    public function __construct(
        public string $operationId,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(self::uuid($json, 'operation_id'));
    }
}
