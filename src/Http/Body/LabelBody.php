<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/** The body of PATCH /photos/{photo_id} (Python's `LabelIn`). */
final readonly class LabelBody extends JsonBody
{
    public function __construct(
        public string $label,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(self::requiredString($json, 'label'));
    }
}
