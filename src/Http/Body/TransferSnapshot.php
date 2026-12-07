<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Exception\ValidationFailed;

/**
 * The snapshot of the item in the body of a transfer (Python's
 * `TransferSnapshotIn`): the fields of the item as the client saw them, without
 * the link and the revision. The store compares the snapshot with the item.
 *
 * A field the request leaves out has the model's default, as in Python; only
 * the note stays away when the request does not name it.
 */
final readonly class TransferSnapshot
{
    /**
     * @param array<mixed, mixed> $json the decoded snapshot
     * @param string $location the field of the snapshot in the body, such as "body.expected"
     *
     * @phpstan-import-type TransferSnapshot from \App\Store\Store as ItemSnapshot
     *
     * @return ItemSnapshot
     *
     * @throws ValidationFailed
     */
    public static function fromJson(array $json, string $location): array
    {
        $fields = [
            'id' => self::requiredInteger($json, 'id', $location),
            'text' => self::requiredString($json, 'text', $location),
            'emoji' => self::string($json, 'emoji', $location),
            'created_at' => self::requiredInteger($json, 'created_at', $location),
            'author' => self::string($json, 'author', $location),
            'done' => self::requiredBoolean($json, 'done', $location),
            'photo' => ($json['photo'] ?? null) === null ? null : self::photo($json, $location),
        ];

        if (!\array_key_exists('note', $json)) {
            return $fields;
        }

        // A snapshot that names its note, even as null, compares the note too (Python's model_fields_set).
        return [...$fields, 'note' => self::string($json, 'note', $location)];
    }

    /**
     * @param array<mixed, mixed> $json
     * @param string $location the field of the snapshot in the body
     *
     * @return array{id: int, name: string, thumb: bool}
     *
     * @throws ValidationFailed
     */
    private static function photo(array $json, string $location): array
    {
        $photo = $json['photo'];
        if (!\is_array($photo)) {
            throw new ValidationFailed("$location.photo: Input should be a valid dictionary or object to extract fields from");
        }

        return [
            'id' => self::requiredInteger($photo, 'id', "$location.photo"),
            'name' => self::requiredString($photo, 'name', "$location.photo"),
            'thumb' => self::boolean($photo, 'thumb', "$location.photo") ?? false,
        ];
    }

    /**
     * @param array<mixed, mixed> $json
     */
    private static function requiredString(array $json, string $field, string $location): string
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("$location.$field: Field required");
        }

        return self::string($json, $field, $location)
            ?? throw new ValidationFailed("$location.$field: Input should be a valid string");
    }

    /**
     * @param array<mixed, mixed> $json
     */
    private static function string(array $json, string $field, string $location): ?string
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
     * @param array<mixed, mixed> $json
     */
    private static function requiredInteger(array $json, string $field, string $location): int
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("$location.$field: Field required");
        }

        $value = $json[$field];

        return \is_int($value)
            ? $value
            : throw new ValidationFailed("$location.$field: Input should be a valid integer");
    }

    /**
     * @param array<mixed, mixed> $json
     */
    private static function requiredBoolean(array $json, string $field, string $location): bool
    {
        if (!\array_key_exists($field, $json)) {
            throw new ValidationFailed("$location.$field: Field required");
        }

        $value = $json[$field];

        return \is_bool($value)
            ? $value
            : throw new ValidationFailed("$location.$field: Input should be a valid boolean");
    }

    /**
     * @param array<mixed, mixed> $json
     */
    private static function boolean(array $json, string $field, string $location): ?bool
    {
        $value = $json[$field] ?? null;
        if ($value === null) {
            return null;
        }

        return \is_bool($value)
            ? $value
            : throw new ValidationFailed("$location.$field: Input should be a valid boolean");
    }
}
