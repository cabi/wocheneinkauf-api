<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers two kinds of requests as the Python API does, because its routes
 * differ from the PHP ones:
 *
 * - HEAD: no route of app/main.py lists it, so a HEAD request gets 405 with
 *   the methods of the first route the path fits. The Symfony router would
 *   answer it like a GET without a body.
 * - A path with a trailing slash: the catch-all route of app/webclient.py
 *   takes it and answers 404 "Not Found". The Symfony router answers with a
 *   redirect to the path without the slash instead.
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
        $redirects = self::REDIRECT_CONTROLLER === $request->attributes->get('_controller');
        $path = $request->getPathInfo();
        if ($redirects) {
            $path = rtrim($path, '/');
            $path = '' === $path ? '/' : $path;
        }

        if ($request->isMethod('HEAD')) {
            $methods = $this->routes->first($path)?->getMethods() ?? [];
            if ($methods !== [] && ! \in_array('HEAD', $methods, true)) {
                throw new MethodNotAllowedHttpException($methods, 'Method Not Allowed');
            }
        }

        if ($redirects) {
            throw new NotFoundHttpException('Not Found');
        }
    }
}
