<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;

/*
 * Response headers of the Python API (FastAPI) that a plain Symfony response
 * gets wrong:
 *
 * - F006: FastAPI sends no Cache-Control unless a route sets it or the
 *   middleware of app/webclient.py:62 does (no-store for the private
 *   sections). ResponseHeaderBag computes "no-cache, private" for a response
 *   without a value of its own.
 * - F008: the web routes answer like app/webclient.py: the 404 of the
 *   catch-all is FastAPI's bare JSON error (a), and the redirect from the
 *   bare API prefix has an empty body (b, webclient.py:43).
 */

/**
 * Sends the request and expects that the answer carries no Cache-Control header.
 *
 * @param array{json?: array<string, mixed>, raw?: string, query?: array<string, bool|float|int|string|null>, headers?: array<string, list<string>|string>, server?: array<string, string>} $options
 */
function expectNoCacheControl(string $method, string $uri, array $options = []): ApiResponse
{
    $response = ApiTestCase::request($method, $uri, $options);

    expect($response->headers)->not->toHaveKey('cache-control');

    return $response;
}

/** The 404 of the web catch-all: FastAPI's JSON error and none of the web shell's headers. */
function expectBareWebNotFound(string $path): void
{
    $response = ApiTestCase::request('GET', $path);

    expect($response->status)->toBe(404)
        ->and($response->raw)->toBe('{"detail":"Not Found"}')
        ->and($response->headers['content-type'] ?? null)->toBe('application/json')
        ->and($response->headers)->not->toHaveKeys(['content-security-policy', 'referrer-policy', 'x-content-type-options']);
}

describe('response headers', function (): void {
    describe('Cache-Control (F006)', function (): void {
        it('extra: sends no Cache-Control where the Python API sends none (app/main.py has no cache headers)', function (): void {
            $health = expectNoCacheControl('GET', '/healthz');
            expect($health->status)->toBe(200)->and($health->raw)->toBe('{"ok":true}');

            expect(expectNoCacheControl('GET', '/info')->status)->toBe(200);
            expect(expectNoCacheControl('GET', '/words')->status)->toBe(200);
            expect(expectNoCacheControl('GET', '/privacy')->status)->toBe(200);

            $notFound = expectNoCacheControl('GET', '/nonexistent');
            expect($notFound->status)->toBe(404);
        });

        it('extra: keeps the explicit Cache-Control values of the no-store sections', function (): void {
            $list = ApiTestCase::request('GET', '/list');
            expect($list->status)->toBe(404)
                ->and($list->headers['cache-control'] ?? null)->toBe('no-store');

            $items = ApiTestCase::request('POST', '/lists', ['json' => []]);
            expect($items->status)->toBe(422)
                ->and($items->headers['cache-control'] ?? null)->toBe('no-store');

            // PHP only: the bundle routes are private as well.
            $bundleMiss = ApiTestCase::request('GET', '/bundle');
            expect($bundleMiss->status)->toBe(404)
                ->and($bundleMiss->raw)->toBe('{"detail":"bundle_not_found"}')
                ->and($bundleMiss->headers['cache-control'] ?? null)->toBe('no-store');

            $created = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [ApiTestCase::createList(), ApiTestCase::createList('Arbeit')]]]);
            expect($created->status)->toBe(201)
                ->and($created->headers['cache-control'] ?? null)->toBe('no-store');

            $rejected = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => ['not-a-code']]]);
            expect($rejected->status)->toBe(422)
                ->and($rejected->headers['cache-control'] ?? null)->toBe('no-store');
        });
    });

    describe('web responses (F008)', function (): void {
        it('extra: a 404 of the web catch-all is FastAPI\'s bare JSON error, without the shell\'s security headers (webclient.py:56)', function (): void {
            foreach (['/nonexistent', '/assets/nope.js', '/index.html'] as $path) {
                expectBareWebNotFound($path);
            }
        });

        it('extra: the redirect from the bare API prefix has an empty body (webclient.py:43)', function (): void {
            ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);
            $browser = ApiTestCase::browser();
            $browser->followRedirects(false);

            try {
                $response = ApiTestCase::request('GET', '/einkauf');
            } finally {
                $browser->followRedirects(true);
            }

            expect($response->status)->toBe(308)
                ->and($response->raw)->toBe('')
                ->and($response->headers['location'] ?? null)->toBe('/einkauf/')
                ->and($response->headers['content-length'] ?? null)->toBe('0')
                ->and($response->headers)->not->toHaveKeys(['content-type', 'cache-control']);
        });

        it('extra: every method but GET on the bare API prefix gets 405 Allow GET, HEAD included', function (): void {
            ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);

            foreach (['POST', 'HEAD'] as $method) {
                $response = ApiTestCase::request($method, '/einkauf');
                expect($response->status)->toBe(405)
                    ->and($response->headers['allow'] ?? null)->toBe('GET')
                    ->and($response->headers)->not->toHaveKey('cache-control');
            }
        });

        it('extra: the trailing slash of an API path is a 404 of the catch-all under the prefix too', function (): void {
            ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);

            expectBareWebNotFound('/einkauf/healthz/');
            expect(ApiTestCase::request('GET', '/einkauf/list/')->headers['cache-control'] ?? null)->toBe('no-store');
        });
    });
});
