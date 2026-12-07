<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/** The body of POST /lists and PATCH /list (Python's `NameIn`). */
final readonly class CreateListBody extends JsonBody
{
    public function __construct(
        public string $name,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(self::requiredString($json, 'name'));
    }
}
