<?php

declare(strict_types=1);

namespace App\Http\Body;

use App\Exception\ValidationFailed;
use App\Http\JsonBody;

/** The body of POST /bundles (Python's `BundleIn`): the codes of the lists to share. */
final readonly class CreateBundleBody extends JsonBody
{
    /**
     * @param list<string> $codes
     */
    public function __construct(
        public array $codes,
    ) {
    }

    public static function fromJson(array $json): static
    {
        if (!\array_key_exists('codes', $json)) {
            throw new ValidationFailed('body.codes: Field required');
        }

        $codes = $json['codes'];
        if (!\is_array($codes)) {
            throw new ValidationFailed('body.codes: Input should be a valid list');
        }

        foreach ($codes as $index => $code) {
            if (!\is_string($code)) {
                throw new ValidationFailed("body.codes.$index: Input should be a valid string");
            }
        }

        /** @var list<string> $codes */
        return new self(array_values($codes));
    }
}
