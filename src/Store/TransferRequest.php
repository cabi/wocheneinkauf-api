<?php

declare(strict_types=1);

namespace App\Store;

use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\CleanCode\BooleanArgumentFlag;

/**
 * What a transfer asks for, as transferItem() needs it (the arguments of Python's
 * `transfer_item`): the operation id, the item as the client saw it, the new text
 * and emoji or null to keep the item's, whether to remember the photo (null keeps
 * its state) and the new note.
 *
 * noteGiven tells a missing note from the null that clears the note (Python's UNSET).
 */
final readonly class TransferRequest
{
    /**
     * @phpstan-import-type TextEmoji from Store
 * @phpstan-import-type TransferSnapshot from Store
     *
     * @param TransferSnapshot $expected
     * @param TextEmoji|null $resolved
     */
    // `noteGiven` carries whether the request names the note; it is not a flag of the constructor.
    #[SuppressWarnings(BooleanArgumentFlag::class)]
    public function __construct(
        public string $operation,
        public array $expected,
        public ?array $resolved,
        public ?bool $persist,
        public ?string $note = null,
        public bool $noteGiven = false,
    ) {
    }
}
