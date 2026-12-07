<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/** The body of POST /items/{item_id}/move (Python's `MoveIn`): after is the item the moved one goes behind, null for the first place. */
final readonly class MoveItemBody extends JsonBody
{
    public function __construct(
        public ?int $after,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(self::integer($json, 'after'));
    }
}
