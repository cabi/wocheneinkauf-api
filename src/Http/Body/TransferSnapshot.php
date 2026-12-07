<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Exception\ValidationFailed;
use App\Http\JsonBody;

/**
 * The snapshot of the item in the body of a transfer (Python's
 * `TransferSnapshotIn`): the fields of the item as the client saw them, without
 * the link and the revision. The store compares the snapshot with the item.
 *
 * A field the request leaves out has the model's default, as in Python; only
 * the note stays away when the request does not name it.
 *
 * The fields are validated by the field validators of JsonBody, at the location
 * of the snapshot (such as "body.expected"), so that an error names the nested
 * field as FastAPI does.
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
            'id' => JsonBody::requiredInteger($json, 'id', $location),
            'text' => JsonBody::requiredString($json, 'text', $location),
            'emoji' => JsonBody::string($json, 'emoji', $location),
            'created_at' => JsonBody::requiredInteger($json, 'created_at', $location),
            'author' => JsonBody::string($json, 'author', $location),
            'done' => JsonBody::requiredBoolean($json, 'done', $location),
            'photo' => ($json['photo'] ?? null) === null ? null : self::photo($json, $location),
        ];

        if (!\array_key_exists('note', $json)) {
            return $fields;
        }

        // A snapshot that names its note, even as null, compares the note too (Python's model_fields_set).
        return [...$fields, 'note' => JsonBody::string($json, 'note', $location)];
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
            'id' => JsonBody::requiredInteger($photo, 'id', "$location.photo"),
            'name' => JsonBody::requiredString($photo, 'name', "$location.photo"),
            'thumb' => JsonBody::boolean($photo, 'thumb', "$location.photo") ?? false,
        ];
    }
}
