<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * The action a request was routed to, for the request listeners that look at
 * the action's attributes and parameters. The router names the action in the
 * `_controller` request attribute ("App\Controller\ListsController::getList").
 *
 * The listeners reflect on that name instead of asking the ControllerResolver
 * for the controller: the resolver instantiates a controller that is not a
 * service without its dependencies, and a request listener must not do that
 * before the controller runs.
 */
final class ControllerAction
{
    /** @var array<string, \ReflectionMethod|null> */
    private static array $actions = [];

    public static function forRequest(Request $request): ?\ReflectionMethod
    {
        $controller = $request->attributes->get('_controller');
        if (! \is_string($controller) || ! str_starts_with($controller, 'App\\')) {
            // Also the redirect controller of the router (a trailing slash), which has no action of its own.
            return null;
        }

        return self::$actions[$controller] ??= self::reflect($controller);
    }

    /**
     * The action of a main request, or null for a sub-request (which belongs to
     * its main request and was handled there) or for a request without an
     * action of this application.
     */
    public static function forMainRequest(RequestEvent $event): ?\ReflectionMethod
    {
        return $event->isMainRequest() ? self::forRequest($event->getRequest()) : null;
    }

    private static function reflect(string $controller): ?\ReflectionMethod
    {
        if (!str_contains($controller, '::')) {
            return null;
        }

        [$class, $method] = explode('::', $controller, 2);

        return class_exists($class) && method_exists($class, $method)
            ? new \ReflectionMethod($class, $method)
            : null;
    }
}
