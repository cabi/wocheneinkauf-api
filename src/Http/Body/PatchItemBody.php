<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/**
 * The body of PATCH /items/{item_id} (Python's `PatchIn`). A missing field
 * keeps the item's value. A note counts as changed whenever the request names
 * it, so noteGiven tells a missing note from the null that clears the note.
 */
final readonly class PatchItemBody extends JsonBody
{
    public function __construct(
        public ?string $text,
        public ?bool $done,
        public ?bool $persist,
        public ?string $note,
        public bool $noteGiven,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(
            self::string($json, 'text'),
            self::boolean($json, 'done'),
            self::boolean($json, 'persist'),
            self::string($json, 'note'),
            self::has($json, 'note'),
        );
    }

    /** Whether the request names no field to change (Python's `nothing to change`). */
    public function changesNothing(): bool
    {
        return $this->text === null && $this->done === null && $this->persist === null && !$this->noteGiven;
    }
}
