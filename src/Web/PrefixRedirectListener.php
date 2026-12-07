<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\Settings;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Redirects the bare prefix ("/einkauf") to the shell ("/einkauf/"), as
 * webclient.install() registers it in the Python source. The router cannot
 * express this route: a static route for "/einkauf" makes the router answer
 * "/einkauf/" with its own 301 redirect to "/einkauf", and the shell route
 * "/einkauf/" alone answers "/einkauf" with a 301 redirect too. The listener
 * therefore runs before the router. The route is registered for GET only: every
 * other method gets the 405 of a route that does not fit the method.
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

        if ('' === $prefix || ! $event->isMainRequest() || $prefix !== rawurldecode($request->getPathInfo())) {
            return;
        }

        if (! $request->isMethod('GET')) {
            throw new MethodNotAllowedHttpException(['GET'], 'Method Not Allowed');
        }

        $event->setResponse(new Response('', 308, ['Location' => $prefix.'/', 'Content-Length' => '0']));
    }
}
