<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Settings;
use App\Events\EventSlots;
use App\Events\RevisionPoller;
use App\Exception\ListNotFound;
use App\Exception\RateLimited;
use App\Http\ApiResponse;
use App\Security\RequiresList;
use App\Store\ListRow;
use Symfony\Component\Routing\Attribute\Route;

/** The events route of app/main.py: events. */
final readonly class EventsController
{
    public function __construct(
        private RevisionPoller $poller,
        private EventSlots $slots,
        private Settings $settings,
    ) {
    }

    /**
     * Long polling: answers {revision} once it is greater than `since`, or the
     * current revision after WOCHENEINKAUF_LONG_POLL_SECONDS; 404 when the list
     * was deleted meanwhile. PHP only: 429 with Retry-After when the long polls
     * that wait at once have reached a cap (App\Events\EventSlots).
     */
    #[RequiresList]
    #[Route('/events', name: 'events', methods: ['GET'])]
    public function events(ListRow $current_list, int $since = 0): ApiResponse
    {
        $locks = $this->slots->acquire($current_list->id);
        if ($locks === null) {
            // A refused poll waits a fifth of a long poll before it asks again.
            throw new RateLimited(max(1, intdiv($this->settings->longPollSeconds, 5)));
        }

        try {
            $revision = $this->poller->wait($current_list->id, $since, $this->settings->longPollSeconds);
        } finally {
            $this->slots->release($locks);
        }

        if ($revision === null) {
            throw new ListNotFound();
        }

        return new ApiResponse(['revision' => $revision]);
    }
}
