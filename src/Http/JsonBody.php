<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ValidationFailed;
use Symfony\Component\HttpFoundation\Request;

/**
 * The JSON body of a request, validated the way FastAPI validates a body
 * model: a field that is missing, null or of another type fails with 422 and
 * the detail "<location>: <message>" (plan decision 3).
 *
 * JsonSyntaxListener and JsonBodyListener find the parameter of a JsonBody
 * subclass of an action here. JsonBodyListener decodes the body and stores the
 * object in the request attribute of that parameter's name.
 *
 * The field validators take the location of the field for the error message:
 * "body" for a field of the body itself, or the path of a nested model, such as
 * "body.expected" for the snapshot of a transfer (TransferSnapshot).
 */
abstract readonly class JsonBody
{
    /**
     * @param array<string, mixed> $json the decoded body, an object
     *
     * @throws ValidationFailed
     */
    abstract public static function fromJson(array $json): static;

    /**
     * The name and class of the action's parameter of a JsonBody subclass.
     *
     * @return array{string, class-string<self>}|null
     */
    public static function parameter(\ReflectionMethod $action): ?array
    {
        foreach ($action->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin() && is_subclass_of($type->getName(), self::class)) {
                /** @var class-string<self> $class */
                $class = $type->getName();

                return [$parameter->getName(), $class];
            }
        }

        return null;
    }

    /**
     * Whether FastAPI reads the body as JSON: the Content-Type is
     * application/json or application/<subtype>+json, in any case and with or
     * without parameters. A missing Content-Type is not JSON: FastAPI 0.165
     * (strict_content_type on) then reads the body as raw bytes.
     */
    public static function isJson(Request $request): bool
    {
        $contentType = $request->headers->get('Content-Type');
        if ($contentType === null || $contentType === '') {
            return false;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/json'
            || (str_starts_with($mediaType, 'application/') && str_ends_with($mediaType, '+json'));
    }

    /**
     * A string field the request must carry.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final public static function requiredString(array $json, string $field, string $location = 'body'): string
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("$location.$field: Field required");
        }

        return self::string($json, $field, $location)
            ?? throw new ValidationFailed("$location.$field: Input should be a valid string");
    }

    /**
     * A string field that may be missing or null.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final public static function string(array $json, string $field, string $location = 'body'): ?string
    {
        $value = $json[$field] ?? null;
        if ($value === null) {
            return null;
        }

        return \is_string($value)
            ? $value
            : throw new ValidationFailed("$location.$field: Input should be a valid string");
    }

    /**
     * An integer field the request must carry.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final public static function requiredInteger(array $json, string $field, string $location = 'body'): int
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("$location.$field: Field required");
        }

        return self::integerValue($json[$field], "$location.$field");
    }

    /**
     * An integer field that may be missing or null.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final public static function integer(array $json, string $field, string $location = 'body'): ?int
    {
        $value = $json[$field] ?? null;

        return $value === null ? null : self::integerValue($value, "$location.$field");
    }

    /**
     * An integer value of a JSON body, converted the way pydantic's lax mode
     * converts it (the request models of app/main.py): an int stays, true and
     * false become 1 and 0, a float must be whole and fit in 64 bits, and a
     * string is parsed by RequestParams::integer().
     */
    final public static function integerValue(mixed $value, string $location): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (\is_float($value)) {
            // A float outside the 64-bit range fails in Python as well.
            if ($value < -9223372036854775808.0 || $value >= 9223372036854775808.0) {
                throw new ValidationFailed("$location: " . RequestParams::INTEGER_OVERFLOW);
            }
            if (\floor($value) !== $value) {
                throw new ValidationFailed("$location: Input should be a valid integer, got a number with a fractional part");
            }

            return (int) $value;
        }
        if (\is_string($value)) {
            return RequestParams::integer($value, $location);
        }

        throw new ValidationFailed("$location: Input should be a valid integer");
    }

    /**
     * A boolean field the request must carry.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final public static function requiredBoolean(array $json, string $field, string $location = 'body'): bool
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("$location.$field: Field required");
        }

        return self::booleanValue($json[$field], "$location.$field");
    }

    /**
     * A boolean field that may be missing or null.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final public static function boolean(array $json, string $field, string $location = 'body'): ?bool
    {
        $value = $json[$field] ?? null;

        return $value === null ? null : self::booleanValue($value, "$location.$field");
    }

    /**
     * A boolean value of a JSON body, converted the way pydantic's lax mode
     * converts it: true and false stay, 1 and 0 become true and false and every
     * other whole number is an error, a float with a fraction is an error of the
     * type, and a string is parsed by RequestParams::boolean().
     */
    final public static function booleanValue(mixed $value, string $location): bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => throw new ValidationFailed("$location: Input should be a valid boolean, unable to interpret input"),
            };
        }
        if (\is_float($value)) {
            if ($value === 1.0) {
                return true;
            }
            if ($value === 0.0) {
                return false;
            }
            if (\floor($value) === $value) {
                throw new ValidationFailed("$location: Input should be a valid boolean, unable to interpret input");
            }

            throw new ValidationFailed("$location: Input should be a valid boolean");
        }
        if (\is_string($value)) {
            return RequestParams::boolean($value, $location);
        }

        throw new ValidationFailed("$location: Input should be a valid boolean");
    }

    /**
     * Whether the request names the field at all (null counts as named).
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final protected static function has(array $json, string $field): bool
    {
        return \array_key_exists($field, $json);
    }

    /**
     * A field that must be there and must be an object, as a dictionary of
     * its fields (Python's validation of a nested model).
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     *
     * @return array<mixed, mixed>
     */
    final protected static function requiredObject(array $json, string $field): array
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("body.$field: Field required");
        }

        $value = $json[$field];

        return \is_array($value)
            ? $value
            : throw new ValidationFailed("body.$field: Input should be a valid dictionary or object to extract fields from");
    }

    /**
     * A field that must be there and must be a UUID, which comes back in the
     * 32-character form of Python's `UUID.hex`: the transfer receipts are
     * stored under it.
     *
     * @param array<mixed, mixed> $json the decoded object that holds the field
     */
    final protected static function uuid(array $json, string $field): string
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("body.$field: Field required");
        }

        $value = $json[$field];
        if (!\is_string($value)) {
            throw new ValidationFailed("body.$field: Input should be a valid UUID");
        }

        $hex = strtolower(str_replace(['urn:uuid:', '{', '}', '-'], '', $value));
        if (preg_match('/^[0-9a-f]{32}$/D', $hex) !== 1) {
            throw new ValidationFailed("body.$field: Input should be a valid UUID, unable to parse string as an UUID");
        }

        return $hex;
    }
}
