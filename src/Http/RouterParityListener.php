<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers three kinds of requests as the Python API does, because its routes
 * differ from the PHP ones:
 *
 * - HEAD: no route of app/main.py and app/webclient.py lists HEAD, so a HEAD
 *   request gets 405 with the methods of the first route the path fits. The
 *   Symfony router would answer it like a GET without a body.
 * - A path with a trailing slash that is a route without it, such as
 *   "/healthz/": the Symfony router wants to redirect to that route, while the
 *   catch-all route of app/webclient.py takes the path and answers 404 to GET
 *   and 405 with GET to every other method. Every other trailing-slash path
 *   reaches the catch-all route here too and needs no rule.
 * - The front controller in the URL, such as "/index.php/healthz": no Python
 *   route has it, so the catch-all route answers 404 to GET and 405 with GET
 *   to every other method. Apache hands such a request to PHP with the path
 *   behind the front controller as the path info, and the router would find
 *   the route of that path.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 30)]
final readonly class RouterParityListener
{
    /** What the router names as the controller of its redirect to the path without the trailing slash. */
    private const REDIRECT_CONTROLLER = 'Symfony\\Component\\Routing\\Controller\\RedirectController::urlRedirectAction';

    public function __construct(private MatchingRoute $routes)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (! $event->isMainRequest() || $event->hasResponse()) {
            return;
        }

        $request = $event->getRequest();
        if (self::REDIRECT_CONTROLLER === $request->attributes->get('_controller')) {
            if (! $request->isMethod('GET')) {
                throw new MethodNotAllowedHttpException(['GET'], 'Method Not Allowed');
            }

            throw new NotFoundHttpException('Not Found');
        }

        if (MatchingRoute::namesFrontController($request)) {
            if (! $request->isMethod('GET')) {
                throw new MethodNotAllowedHttpException(['GET'], 'Method Not Allowed');
            }

            throw new NotFoundHttpException('Not Found');
        }

        if ($request->isMethod('HEAD')) {
            $methods = $this->routes->first($request->getPathInfo())?->getMethods() ?? [];
            if ($methods !== [] && ! \in_array('HEAD', $methods, true)) {
                throw new MethodNotAllowedHttpException($methods, 'Method Not Allowed');
            }
        }
    }
}
