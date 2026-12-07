<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ValidationFailed;
use Symfony\Component\HttpFoundation\Request;

/**
 * The int, bool and string parameters of an action, validated the way FastAPI
 * validates path and query parameters. A value that does not parse fails with
 * 422 and the detail "<location>: <message>", with the location "path.<name>"
 * for a path placeholder and "query.<name>" for a query parameter (plan
 * decision 3).
 *
 * - int $name is required: the path placeholder of that name, else the query string.
 * - ?int $name = null is an optional query parameter; null when absent.
 * - bool $name = false is a query parameter; the PHP default when absent.
 * - string $name = 'x' and ?string $name = null are query parameters, passed on as they are.
 *
 * A parsed value replaces the request attribute of the parameter's name (the
 * string of the path), so the RequestAttributeValueResolver passes it on. A
 * parameter that is absent keeps no attribute, and the resolver applies the
 * PHP default.
 */
final class RequestParameters
{
    public static function validate(\ReflectionMethod $action, Request $request): void
    {
        foreach ($action->getParameters() as $parameter) {
            $type = $parameter->getType();
            // An array parameter, such as the lists of a bundle, is a request attribute of the resolver, not client input.
            if ($type instanceof \ReflectionNamedType && \in_array($type->getName(), ['int', 'bool', 'string'], true)) {
                self::validateParameter($parameter, $type, $request);
            }
        }
    }

    private static function validateParameter(
        \ReflectionParameter $parameter,
        \ReflectionNamedType $type,
        Request $request,
    ): void {
        $name = $parameter->getName();
        $fromPath = $request->attributes->has($name);
        // A repeated query key holds its last value (PHP keeps it); a list value (?a[]=1) counts as absent, as in FastAPI.
        $queryValue = $request->query->all()[$name] ?? null;
        $raw = $fromPath ? $request->attributes->getString($name) : (is_string($queryValue) ? $queryValue : null);
        $location = ($fromPath ? 'path.' : 'query.').$name;

        if ($raw === null) {
            if ($type->getName() === 'int' && !$type->allowsNull() && !$parameter->isDefaultValueAvailable()) {
                throw new ValidationFailed("$location: Field required");
            }

            return;
        }

        $parsed = match ($type->getName()) {
            'int' => RequestParams::integer($raw, $location),
            'bool' => RequestParams::boolean($raw, $location),
            'string' => $raw,
            default => null,
        };
        if ($parsed !== null) {
            $request->attributes->set($name, $parsed);
        }
    }
}
