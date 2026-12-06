<?php

declare(strict_types=1);

namespace App\Tests;

/**
 * A decoded HTTP response for the API test helpers.
 *
 * @see ApiTestCase::request()
 */
final readonly class ApiResponse
{
    /**
     * @param array<string, string> $headers response headers, lower-case names, multiple values joined with ", "
     * @param array<string, mixed>  $json    JSON body decoded to an associative array, [] when the body is not a JSON object
     */
    public function __construct(
        public int $status,
        public array $headers,
        public array $json,
        public string $raw,
    ) {
    }
}
