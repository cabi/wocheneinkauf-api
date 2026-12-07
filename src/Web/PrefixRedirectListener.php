<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\Settings;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Redirects the bare prefix ("/einkauf") to the shell ("/einkauf/"), as
 * webclient.install() registers it in the Python source. The router cannot
 * express this route: a static route for "/einkauf" makes the router answer
 * "/einkauf/" with its own 301 redirect to "/einkauf", and the shell route
 * "/einkauf/" alone answers "/einkauf" with a 301 redirect too. The listener
 * therefore runs before the router.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 33)]
final readonly class PrefixRedirectListener
{
    public function __construct(private Settings $settings)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $prefix = $this->settings->apiPrefix;
        $request = $event->getRequest();

        if ('' === $prefix || ! $event->isMainRequest() || ! $request->isMethodCacheable() || $prefix !== $request->getPathInfo()) {
            return;
        }

        $event->setResponse(new RedirectResponse($prefix.'/', 308));
    }
}
