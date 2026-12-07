<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

/*
 * Ports of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_healthz (test_api.py:56)
 */

describe('test_api.py', function (): void {
    it('test_healthz — GET /healthz answers with ok', function (): void {
        $response = ApiTestCase::request('GET', '/healthz');

        expect($response->json)->toBe(['ok' => true]);
    });
});
