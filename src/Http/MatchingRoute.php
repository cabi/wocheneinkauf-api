<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;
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
    private const FRONT_CONTROLLER = '/index.php';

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

    /**
     * Whether the URL names the front controller, as in "/index.php/lists":
     * no Python route has it, so only the catch-all route of app/webclient.py
     * fits such a path. Apache hands the request to PHP with the path behind
     * the front controller as the path info, and the Symfony router would find
     * the route of that path. REQUEST_URI keeps the path the client sent, and
     * PHP_SELF the path as PHP saw it.
     */
    public static function namesFrontController(Request $request): bool
    {
        return self::frontControllerPath($request) !== null;
    }

    /**
     * The path the Python router matched: the request path, or the path as the
     * client sent it when the URL names the front controller (see above).
     */
    public static function pythonPath(Request $request): string
    {
        return self::frontControllerPath($request) ?? $request->getPathInfo();
    }

    /**
     * The decoded path of the first server variable that names the front
     * controller, or null.
     */
    private static function frontControllerPath(Request $request): ?string
    {
        foreach (['REQUEST_URI', 'PHP_SELF'] as $key) {
            $path = parse_url($request->server->getString($key), PHP_URL_PATH);
            if ($path === false || $path === null) {
                continue;
            }
            // The front controller alone is no such path: PHP_SELF names it for every request.
            if (str_starts_with($path, self::FRONT_CONTROLLER) && '/' === ($path[\strlen(self::FRONT_CONTROLLER)] ?? null)) {
                return rawurldecode($path);
            }
        }

        return null;
    }
}
