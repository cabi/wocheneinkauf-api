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
 *   Bytes that are not UTF-8 fail with "Input should be a valid string".
 *
 * A parsed value replaces the request attribute of the parameter's name (the
 * string of the path), so the RequestAttributeValueResolver passes it on. A
 * parameter that is absent keeps no attribute, and the resolver applies the
 * PHP default.
 *
 * integer() and boolean() parse the int and bool fields of a JSON body as
 * well (JsonBody), with the location "body.<name>" there.
 */
final class RequestParams
{
    /**
     * The message pydantic gives for a float that is too large for an int.
     * Python accepts an int of any size, so a digit string never gets this
     * message there; PHP cannot hold more than 64 bits.
     */
    public const INTEGER_OVERFLOW = 'Unable to parse input string as an integer, exceeded maximum size';

    /**
     * Validates the int, bool and string parameters of the action, reading
     * each from the path or the query string.
     *
     * @throws ValidationFailed
     */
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

        // validate() passes int, bool and string parameters only; a string keeps its raw value.
        $request->attributes->set($name, match ($type->getName()) {
            'int' => self::integer($raw, $location),
            'bool' => self::boolean($raw, $location),
            default => self::text($raw, $location, $fromPath),
        });
    }

    /**
     * An int parameter, parsed the way pydantic's lax mode parses a string:
     * Python's int() (digits with single underscores between them, optional
     * sign, surrounding whitespace), else a decimal with a zero fraction.
     * Surrounding whitespace is removed first: every character with the
     * Unicode White_Space property, which pydantic strips as well.
     */
    public static function integer(string|int|float|bool|null $raw, string $location): int
    {
        $string = (string) preg_replace('/^[\p{Z}\s\x{85}]+|[\p{Z}\s\x{85}]+$/u', '', (string) $raw);
        if (preg_match('/^([+-]?[0-9](?:_?[0-9])*)(?:\.0+)?$/D', $string, $match) === 1) {
            $digits = str_replace('_', '', $match[1]);
            if (self::fitsInt($digits)) {
                return (int) $digits;
            }

            throw new ValidationFailed("$location: " . self::INTEGER_OVERFLOW);
        }

        throw new ValidationFailed("$location: Input should be a valid integer, unable to parse string as an integer");
    }

    /**
     * Whether a number of ASCII digits with an optional sign fits into PHP's
     * int, which holds 64 bits.
     */
    private static function fitsInt(string $digits): bool
    {
        $significant = ltrim($digits, '+-0');
        $limit = str_starts_with($digits, '-') ? '9223372036854775808' : '9223372036854775807';

        return \strlen($significant) < 19 || (\strlen($significant) === 19 && strcmp($significant, $limit) <= 0);
    }

    /**
     * A bool parameter, parsed the way pydantic's lax mode parses a string,
     * without whitespace: "true", "1", "t", "yes", "on", "y" and "false",
     * "0", "f", "no", "off", "n" in any case; anything else fails.
     */
    public static function boolean(string|int|float|bool $raw, string $location): bool
    {
        return match (strtolower((string) $raw)) {
            'true', '1', 't', 'yes', 'on', 'y' => true,
            'false', '0', 'f', 'no', 'off', 'n' => false,
            default => throw new ValidationFailed("$location: Input should be a valid boolean, unable to interpret input"),
        };
    }

    /**
     * A string parameter, as pydantic reads it: text. Starlette replaces bytes
     * of the query string that are not UTF-8 with U+FFFD, PHP keeps them, and
     * such a value failed the SQL statement (500) or was stored as "?".
     * A path placeholder needs no check: a path with such bytes matches no
     * route and is a 404.
     */
    private static function text(string $raw, string $location, bool $fromPath): string
    {
        if (!$fromPath && preg_match('//u', $raw) !== 1) {
            throw new ValidationFailed("$location: Input should be a valid string");
        }

        return $raw;
    }
}
