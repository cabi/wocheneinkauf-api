<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

/*
 * Ports of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_healthz (test_api.py:56)
 *
 * PHP only, no pytest twin: /healthz answers 503 when the document root is not
 * public/ (src/Controller/HealthzController.php).
 */

describe('test_api.py', function (): void {
    it('test_healthz — GET /healthz answers with ok', function (): void {
        $response = ApiTestCase::request('GET', '/healthz');

        expect($response->json)->toBe(['ok' => true]);
    });
});

describe('document root', function (): void {
    it('extra: GET /healthz answers 503 when the document root is not public/', function (): void {
        $response = ApiTestCase::request('GET', '/healthz', ['server' => ['DOCUMENT_ROOT' => sys_get_temp_dir()]]);

        expect($response->status)->toBe(503)
            ->and($response->json)->toBe(['detail' => 'document root must be public/'])
            ->and($response->headers['cache-control'] ?? null)->toBe('no-store');
    });

    it('extra: GET /healthz answers 200 for the public/ directory', function (): void {
        $response = ApiTestCase::request('GET', '/healthz', ['server' => ['DOCUMENT_ROOT' => dirname(__DIR__, 2).'/public/']]);

        expect($response->status)->toBe(200)
            ->and($response->json)->toBe(['ok' => true])
            ->and($response->headers)->not->toHaveKey('cache-control');
    });

    it('extra: GET /healthz answers 200 without a DOCUMENT_ROOT, as the test client sends none', function (): void {
        $response = ApiTestCase::request('GET', '/healthz', ['server' => ['DOCUMENT_ROOT' => '']]);

        expect($response->status)->toBe(200)
            ->and($response->json)->toBe(['ok' => true]);
    });
});
