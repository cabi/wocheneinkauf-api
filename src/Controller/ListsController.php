<?php

declare(strict_types=1);

namespace App\Controller;

use App\Codes\CodeGenerator;
use App\Codes\CodeNormalizer;
use App\Exception\ApiException;
use App\Exception\Conflict;
use App\Http\Body\CreateListBody;
use App\Http\ListRequests;
use App\RateLimit\RateLimitService;
use App\Security\RequiresList;
use App\Security\RequiresWritableList;
use App\Store\ListRow;
use App\Store\Store;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\CouplingBetweenObjects;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The list routes of app/main.py: create_list, get_list and rename_list.
 *
 * A controller names the body, the list, the exceptions and the response of
 * each of its routes, so it is coupled to all of them.
 */
#[SuppressWarnings(CouplingBetweenObjects::class)]
final readonly class ListsController
{
    /** How many codes create_list tries before it gives up with a 500. */
    private const CREATE_ATTEMPTS = 3;

    public function __construct(
        private Store $store,
        private ListRequests $lists,
        private RateLimitService $rates,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/lists', name: 'list_create', methods: ['POST'])]
    public function createList(Request $request, CreateListBody $body): JsonResponse
    {
        // The name is checked before the rate limits count the request.
        $name = $this->lists->listName($body->name);
        $this->rates->hitCreate($request);
        $now = $this->clock->now()->getTimestamp();

        for ($attempt = 0; $attempt < self::CREATE_ATTEMPTS; ++$attempt) {
            $code = CodeGenerator::generate();

            try {
                $this->store->createList(CodeNormalizer::hashCode(CodeNormalizer::normalize($code) ?? $code), $name, $now);
            } catch (Conflict) {
                continue;
            }

            return new JsonResponse(['code' => $code, 'name' => $name], 201);
        }

        throw ApiException::couldNotCreateList();
    }

    #[RequiresList]
    #[Route('/list', name: 'list_get', methods: ['GET'])]
    public function getList(ListRow $current_list): JsonResponse
    {
        [$name, $items, $photos, $revision] = $this->store->getList($current_list->id);

        return new JsonResponse(['name' => $name, 'items' => $items, 'photos' => $photos, 'revision' => $revision]);
    }

    #[RequiresWritableList]
    #[Route('/list', name: 'list_rename', methods: ['PATCH'])]
    public function renameList(ListRow $writable_list, CreateListBody $body): JsonResponse
    {
        $name = $this->lists->listName($body->name);

        return new JsonResponse(['name' => $name, 'revision' => $this->store->rename($writable_list->id, $name)]);
    }
}
