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
     * The message pydantic gives for a float that is too large for an int.
     * Python accepts an int of any size, so a digit string never gets this
     * message there; PHP cannot hold more than 64 bits.
     */
    public const INTEGER_OVERFLOW = 'Unable to parse input string as an integer, exceeded maximum size';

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
}
