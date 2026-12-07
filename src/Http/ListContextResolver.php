<?php

declare(strict_types=1);

namespace App\Http;

use App\Bundle\BundleCipher;
use App\Codes\CodeGenerator;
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
 * current_list, writable_list, target_list or bundle. The controller reads it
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
        $request = $event->getRequest();
        $action = ControllerAction::forMainRequest($event);
        if ($action === null) {
            return;
        }

        if ($action->getAttributes(RequiresBundle::class) !== []) {
            $request->attributes->set('bundle', $this->bundle($request));
        }

        if ($action->getAttributes(RequiresWritableList::class) !== []) {
            $list = $this->knownList($request, $this->header($request, 'X-Wocheneinkauf-List'), new ListNotFound());
            $this->rates->hitWrites($list->id);
            $request->attributes->set('writable_list', $list);
        } elseif ($action->getAttributes(RequiresList::class) !== []) {
            $request->attributes->set('current_list', $this->knownList($request, $this->header($request, 'X-Wocheneinkauf-List'), new ListNotFound()));
        }

        if ($action->getAttributes(RequiresTargetList::class) !== []) {
            $list = $this->knownList($request, $this->header($request, 'X-Wocheneinkauf-Target-List'), ApiException::transferTargetNotFound());
            $this->rates->hitWrites($list->id);
            $request->attributes->set('target_list', $list);
        }
    }

    /**
     * The list of a list code in any of its forms, with its last access
     * recorded. An unknown code counts in the not_found bucket and answers
     * with the given error.
     */
    private function knownList(Request $request, ?string $code, ApiException $notFound): ListRow
    {
        $list = $this->findList($code);
        if ($list === null) {
            $this->rates->hitNotFound($request);

            throw $notFound;
        }

        $this->store->touch($list->id, $this->clock->now()->getTimestamp());

        return $list;
    }

    /** The list of a list code, or null when the code is not one of a list. */
    private function findList(?string $code): ?ListRow
    {
        $normalized = CodeNormalizer::normalizeHeader($code ?? '');

        return $normalized === null ? null : $this->store->findList(CodeNormalizer::hashCode($normalized));
    }

    /**
     * The lists of the X-Wocheneinkauf-Bundle header (Python's `get_bundle`):
     * the bundle's codes with the names of their lists, in the bundle's
     * order. A list that is gone is left out; a bundle without a list left,
     * an unknown or an expired token answers 404, after the not_found bucket
     * counted it. The lists are not touched.
     *
     * @return list<array{code: string, name: string}>
     */
    private function bundle(Request $request): array
    {
        $lists = [];
        $token = CodeNormalizer::normalizeHeader($this->header($request, 'X-Wocheneinkauf-Bundle') ?? '');
        if ($token !== null) {
            $payload = $this->store->findBundle(BundleCipher::tokenHash($token), $this->clock->now()->getTimestamp());
            $lists = $payload === null ? [] : $this->bundleLists($token, $payload);
        }

        if ($lists === []) {
            $this->rates->hitNotFound($request);

            throw ApiException::bundleNotFound();
        }

        return $lists;
    }

    /**
     * The lists of a bundle's payload that still exist, with their codes in
     * the grouped form the clients show.
     *
     * @return list<array{code: string, name: string}>
     */
    private function bundleLists(string $token, string $payload): array
    {
        try {
            $codes = BundleCipher::unseal($token, $payload);
        } catch (\ValueError) {
            return [];
        }

        $hashes = array_map(CodeNormalizer::hashCode(...), $codes);
        $names = $this->store->listNames($hashes);

        $lists = [];
        foreach ($codes as $index => $code) {
            if (isset($names[$hashes[$index]])) {
                $lists[] = ['code' => CodeGenerator::format($code), 'name' => $names[$hashes[$index]]];
            }
        }

        return $lists;
    }

    /**
     * A header sent twice: Starlette's Headers.get() reads the first LINE (app/main.py),
     * and HeaderBag keeps the first value when values arrive apart. Repeated lines that a
     * client, a proxy or the SAPI joined with ", " arrive as one value everywhere, and such
     * a value is not a code: it is rejected here like in the source, never cut apart.
     */
    private function header(Request $request, string $name): ?string
    {
        $value = $request->headers->all($name)[0] ?? null;

        return $value;
    }
}
