<?php

declare(strict_types=1);

namespace App\Transfers;

/**
 * What a transfer asks for, before the text and the note are cleaned: the
 * fields of the body of POST /items/{item_id}/transfer. The controller maps
 * App\Http\Body\TransferBody into it, so that this layer does not import the
 * body classes of the HTTP layer.
 */
final readonly class TransferInput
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
}
