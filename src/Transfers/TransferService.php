<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Config\Settings;
use App\Http\Body\TransferBody;
use App\Http\ListRequests;
use App\Store\ListRow;
use App\Store\Store;
use App\Store\TransferRequest;
use Psr\Clock\ClockInterface;

/**
 * The transfer use case behind POST /items/{item_id}/transfer and its undo
 * (app/main.py transfer_item and undo_transfer): the text and the note of the
 * request are cleaned as for an item change, then the store moves the item or
 * answers the receipt of the operation.
 */
final readonly class TransferService
{
    public function __construct(
        private Store $store,
        private ListRequests $lists,
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @phpstan-import-type TransferResult from Store
     *
     * @return TransferResult
     */
    public function transfer(ListRow $source, ListRow $target, int $itemId, TransferBody $body): array
    {
        $resolved = $body->text === null ? null : $this->lists->resolveText($body->text);
        if ($resolved !== null) {
            $this->lists->checkLength($resolved[0]);
        }

        $note = $body->noteGiven ? $this->lists->cleanNote($body->note) : null;

        return $this->store->transferItem(
            $source->id,
            $target->id,
            $itemId,
            new TransferRequest($body->operationId, $body->expected, $resolved, $body->persist, $note, $body->noteGiven),
            $this->clock->now()->getTimestamp(),
            $this->settings->maxPersistentPhotos,
        );
    }

    /**
     * @return array{ok: true}
     */
    public function undo(ListRow $source, ListRow $target, int $itemId, string $operationId): array
    {
        return $this->store->undoTransfer($source->id, $target->id, $itemId, $operationId, $this->clock->now()->getTimestamp());
    }
}
