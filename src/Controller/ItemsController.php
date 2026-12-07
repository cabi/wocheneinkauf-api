<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Settings;
use App\Exception\ApiException;
use App\Http\Body\AddItemsBody;
use App\Http\Body\MoveItemBody;
use App\Http\Body\PatchItemBody;
use App\Http\ListRequests;
use App\Security\RequiresWritableList;
use App\Store\ListRow;
use App\Store\Store;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\CleanCode\BooleanArgumentFlag;
use PHPMD\Rule\Design\CouplingBetweenObjects;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The item routes of app/main.py: add_items, update_item, move_item,
 * delete_item and the removal of all done items.
 *
 * A controller names the body, the list, the exceptions and the response of
 * each of its routes, so it is coupled to all of them.
 */
#[SuppressWarnings(CouplingBetweenObjects::class)]
final readonly class ItemsController
{
    public function __construct(
        private Store $store,
        private ListRequests $lists,
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    #[RequiresWritableList]
    #[Route('/items', name: 'item_add', methods: ['POST'])]
    public function addItems(ListRow $writable_list, AddItemsBody $body): JsonResponse
    {
        $author = $this->lists->normalizeAuthor($body->author);
        $note = $this->lists->cleanNote($body->note);
        $now = $this->clock->now()->getTimestamp();

        if ($body->photoId !== null) {
            $textEmoji = $body->text === null ? null : $this->lists->resolveText($body->text);
            if ($textEmoji !== null) {
                $this->lists->checkLength($textEmoji[0]);
            }

            [$item, $revision] = $this->store->addPhotoItem($writable_list->id, $body->photoId, $textEmoji, $author, $now, $this->lists->resolve(...), $note);

            return new JsonResponse(['created' => [$item], 'skipped' => 0, 'revision' => $revision]);
        }

        $items = $this->lists->splitBulk($body->text ?? '');
        if ($items === []) {
            throw ApiException::emptyText();
        }

        foreach ($items as [$text]) {
            $this->lists->checkLength($text);
        }

        [$created, $skipped, $revision] = $this->store->addItems($writable_list->id, $items, $author, $now, $note);

        return new JsonResponse(['created' => $created, 'skipped' => $skipped, 'revision' => $revision]);
    }

    #[RequiresWritableList]
    #[Route('/items/{item_id}', name: 'item_update', methods: ['PATCH'])]
    public function updateItem(int $item_id, ListRow $writable_list, PatchItemBody $body, ?int $base = null): JsonResponse
    {
        $note = $body->noteGiven ? $this->lists->cleanNote($body->note) : null;
        if ($body->changesNothing()) {
            throw ApiException::nothingToChange();
        }

        $textEmoji = $body->text === null ? null : $this->lists->resolveText($body->text);
        if ($textEmoji !== null) {
            $this->lists->checkLength($textEmoji[0]);
        }

        $item = $this->store->updateItem(
            $writable_list->id,
            $item_id,
            $textEmoji,
            $body->done,
            $body->persist,
            $this->settings->maxPersistentPhotos,
            $note,
            $body->noteGiven,
            $base,
        );

        return new JsonResponse($item);
    }

    #[RequiresWritableList]
    #[Route('/items/{item_id}/move', name: 'item_move', methods: ['POST'])]
    public function moveItem(int $item_id, ListRow $writable_list, MoveItemBody $body): JsonResponse
    {
        if ($body->after === $item_id) {
            throw ApiException::cannotMoveAfterItself();
        }

        return new JsonResponse(['ok' => true, 'revision' => $this->store->moveItem($writable_list->id, $item_id, $body->after)]);
    }

    #[RequiresWritableList]
    #[Route('/items/{item_id}', name: 'item_delete', methods: ['DELETE'])]
    public function deleteItem(int $item_id, ListRow $writable_list, ?int $base = null): JsonResponse
    {
        return new JsonResponse(['ok' => true, 'revision' => $this->store->deleteItem($writable_list->id, $item_id, $this->clock->now()->getTimestamp(), $base)]);
    }

    #[RequiresWritableList]
    #[Route('/items', name: 'items_delete_done', methods: ['DELETE'])]
    // `done` is the query parameter of app/main.py (done: bool = False), not a flag of this method.
    #[SuppressWarnings(BooleanArgumentFlag::class)]
    public function deleteDone(ListRow $writable_list, bool $done = false): JsonResponse
    {
        if (!$done) {
            throw ApiException::onlyDoneSupported();
        }

        [$removed, $revision] = $this->store->deleteDone($writable_list->id, $this->clock->now()->getTimestamp());

        return new JsonResponse(['ok' => true, 'removed' => $removed, 'revision' => $revision]);
    }
}
