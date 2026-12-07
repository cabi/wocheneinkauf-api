<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The first route a request path fits, whatever the request method is.
 *
 * FastAPI tries the routes of app/main.py in order and answers 405 with the
 * methods of the first route that fits the path (each Python route has one
 * method). The Symfony router merges the methods of every route that fits the
 * path instead, so the Allow header of a 405 is derived from this lookup.
 */
final readonly class MatchingRoute
{
    public function __construct(private RouterInterface $router)
    {
    }

    public function first(string $path): ?Route
    {
        // Starlette matches the decoded path (scope["path"]), as the Symfony router does.
        $path = rawurldecode($path);

        foreach ($this->router->getRouteCollection()->all() as $route) {
            if (1 === preg_match($route->compile()->getRegex(), $path)) {
                return $route;
            }
        }

        return null;
    }
}
