<?php

declare(strict_types=1);

namespace App\Tests\E2E;

/**
 * Response of a black-box request, shaped like ApiTestCase's ApiResponse.
 */
final readonly class E2EResponse
{
    /**
     * @param array<string, string> $headers lower-case names, several values joined with ", "
     * @param array<string, mixed>  $json    decoded object, empty when the body is not a JSON object
     */
    public function __construct(
        public int $status,
        public array $headers,
        public array $json,
        public string $raw,
    ) {
    }
}
