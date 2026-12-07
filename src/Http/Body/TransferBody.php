<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/**
 * The body of POST /items/{item_id}/transfer (Python's `TransferIn`). The
 * operation id is a UUID in any of its text forms and is kept as its 32 hex
 * digits (Python's UUID.hex). A missing text and a missing persist keep the
 * item's values; a note counts as changed whenever the request names it.
 */
final readonly class TransferBody extends JsonBody
{
    /**
     * @phpstan-import-type TransferSnapshot from \App\Store\Store as ItemSnapshot
     *
     * @param ItemSnapshot $expected
     */
    public function __construct(
        public string $operationId,
        public array $expected,
        public ?string $text,
        public ?bool $persist,
        public ?string $note,
        public bool $noteGiven,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(
            self::uuid($json, 'operation_id'),
            TransferSnapshot::fromJson(self::requiredObject($json, 'expected'), 'body.expected'),
            self::string($json, 'text'),
            self::boolean($json, 'persist'),
            self::string($json, 'note'),
            self::has($json, 'note'),
        );
    }
}
