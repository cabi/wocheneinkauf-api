<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Settings;
use App\Events\RevisionPoller;
use App\Exception\ListNotFound;
use App\Security\RequiresList;
use App\Store\ListRow;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The events route of app/main.py: events. */
final readonly class EventsController
{
    public function __construct(
        private RevisionPoller $poller,
        private Settings $settings,
    ) {
    }

    /**
     * Long polling: answers {revision} once it is greater than `since`, or the
     * current revision after WOCHENEINKAUF_LONG_POLL_SECONDS; 404 when the list
     * was deleted meanwhile.
     */
    #[RequiresList]
    #[Route('/events', name: 'events', methods: ['GET'])]
    public function events(ListRow $current_list, int $since = 0): JsonResponse
    {
        $revision = $this->poller->wait($current_list->id, $since, $this->settings->longPollSeconds);

        if ($revision === null) {
            throw new ListNotFound();
        }

        return new JsonResponse(['revision' => $revision]);
    }
}
