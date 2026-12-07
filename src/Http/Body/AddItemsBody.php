<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Http\JsonBody;

/**
 * The body of POST /items (Python's `AddIn`). With photoId the item shows an
 * existing photo of the list and text is its caption; otherwise text is the
 * bulk input.
 */
final readonly class AddItemsBody extends JsonBody
{
    public function __construct(
        public ?string $text,
        public ?string $author,
        public ?int $photoId,
        public ?string $note,
    ) {
    }

    public static function fromJson(array $json): static
    {
        return new self(
            self::string($json, 'text'),
            self::string($json, 'author'),
            self::integer($json, 'photo_id'),
            self::string($json, 'note'),
        );
    }
}
