<?php

declare(strict_types=1);

namespace App\Http;

use App\Codes\CodeNormalizer;
use App\Exception\ApiException;
use App\Exception\ListNotFound;
use App\RateLimit\RateLimitService;
use App\Security\RequiresBundle;
use App\Security\RequiresList;
use App\Security\RequiresTargetList;
use App\Security\RequiresWritableList;
use App\Store\ListRow;
use App\Store\Store;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\CouplingBetweenObjects;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Resolves the lists an action works on, from the request headers, as the
 * dependencies of app/main.py do (plan decision 4). An action says what it
 * needs with the Requires* attributes; this listener stores each list in the
 * request attribute that is named after the Python dependency:
 * current_list, writable_list or target_list. The controller reads it
 * through a parameter of that name.
 *
 * Resolving has side effects, in this order: the list's last access is
 * recorded, a request with an unknown list or bundle counts in the
 * not_found bucket before it gets its 404, and each write to a list counts in
 * the writes bucket. The source list of a transfer is resolved before the
 * target list. A bundle read never touches the lists.
 *
 * The resolver is coupled to every attribute it resolves and to the store
 * and the rate limits, which is what resolving means here.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 8)]
#[SuppressWarnings(CouplingBetweenObjects::class)]
final readonly class ListContextResolver
{
    public function __construct(
        private Store $store,
        private RateLimitService $rates,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $action = ControllerAction::forRequest($request);
        if ($action === null) {
            return;
        }

        if ($action->getAttributes(RequiresBundle::class) !== []) {
            // The bundle lookup (Store::findBundle) comes with package B3; until then the
            // attribute must fail loudly instead of letting a route run without a bundle.
            throw new \LogicException('RequiresBundle is not resolved yet: the bundle lookup is part of package B3.');
        }

        if ($action->getAttributes(RequiresWritableList::class) !== []) {
            $list = $this->currentList($request, $request->headers->get('X-Wocheneinkauf-List'));
            $this->rates->hitWrites($list->id);
            $request->attributes->set('writable_list', $list);
        } elseif ($action->getAttributes(RequiresList::class) !== []) {
            $request->attributes->set('current_list', $this->currentList($request, $request->headers->get('X-Wocheneinkauf-List')));
        }

        if ($action->getAttributes(RequiresTargetList::class) !== []) {
            $request->attributes->set('target_list', $this->targetList($request));
        }
    }

    /**
     * The list of a list code in any of its forms (Python's `current_list`).
     * An unknown code counts in the not_found bucket and answers 404.
     */
    private function currentList(Request $request, ?string $code): ListRow
    {
        $normalized = CodeNormalizer::normalize($code ?? '');
        $list = $normalized === null ? null : $this->store->findList(CodeNormalizer::hashCode($normalized));
        if ($list === null) {
            $this->rates->hitNotFound($request);

            throw ApiException::listNotFound();
        }

        $this->store->touch($list->id, $this->clock->now()->getTimestamp());

        return $list;
    }

    /**
     * The list of the X-Wocheneinkauf-Target-List header, as a list one may
     * write to (Python's `target_list`): the not_found bucket counts an
     * unknown target, the writes bucket counts the target list.
     */
    private function targetList(Request $request): ListRow
    {
        try {
            $list = $this->currentList($request, $request->headers->get('X-Wocheneinkauf-Target-List'));
        } catch (ListNotFound) {
            throw ApiException::transferTargetNotFound();
        }

        $this->rates->hitWrites($list->id);

        return $list;
    }
}
