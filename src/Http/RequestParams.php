<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ValidationFailed;

/**
 * A query or path parameter of an int or bool field, parsed the way FastAPI
 * parses it. A value that does not parse fails with 422 and the detail
 * "<location>: <message>" (plan decision 3).
 */
final class RequestParams
{
    /**
     * An int parameter, parsed the way pydantic's lax mode parses a string:
     * Python's int() (digits with single underscores between them, optional
     * sign, surrounding whitespace), else a decimal with a zero fraction.
     */
    public static function integer(string|int|float|bool|null $raw, string $location): int
    {
        $string = trim((string) $raw);
        if (preg_match('/^[+-]?[0-9](?:_?[0-9])*$/', $string) === 1) {
            return (int) str_replace('_', '', $string);
        }
        if (preg_match('/^[+-]?[0-9]+(?:\.0+)?$/D', $string) === 1) {
            return (int) $string;
        }

        throw new ValidationFailed("$location: Input should be a valid integer, unable to parse string as an integer");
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
}
