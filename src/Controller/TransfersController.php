<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\ApiResponse;
use App\Http\Body\TransferBody;
use App\Http\Body\UndoTransferBody;
use App\Security\RequiresTargetList;
use App\Security\RequiresWritableList;
use App\Store\ListRow;
use App\Transfers\TransferInput;
use App\Transfers\TransferService;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The transfer routes of app/main.py: transfer_item and undo_transfer. The
 * source list is the list one writes to, the target list comes from the
 * X-Wocheneinkauf-Target-List header.
 */
final readonly class TransfersController
{
    public function __construct(
        private TransferService $transfers,
    ) {
    }

    #[RequiresWritableList]
    #[RequiresTargetList]
    #[Route('/items/{item_id}/transfer', name: 'item_transfer', methods: ['POST'])]
    public function transfer(int $item_id, ListRow $writable_list, ListRow $target_list, TransferBody $body): ApiResponse
    {
        $input = new TransferInput($body->operationId, $body->expected, $body->text, $body->persist, $body->note, $body->noteGiven);

        return new ApiResponse($this->transfers->transfer($writable_list, $target_list, $item_id, $input));
    }

    #[RequiresWritableList]
    #[RequiresTargetList]
    #[Route('/items/{item_id}/transfer/undo', name: 'item_transfer_undo', methods: ['POST'])]
    public function undo(int $item_id, ListRow $writable_list, ListRow $target_list, UndoTransferBody $body): ApiResponse
    {
        return new ApiResponse($this->transfers->undo($writable_list, $target_list, $item_id, $body->operationId));
    }
}
