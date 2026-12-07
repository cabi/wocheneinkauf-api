<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

/*
 * Wire-level parity with the Python API (FastAPI) where its routes differ from
 * the Symfony ones:
 *
 * - F001: a path with a trailing slash hits the catch-all route of
 *   app/webclient.py:46 and answers 404 "Not Found" to GET and 405 Allow GET
 *   to every other method (the middleware at webclient.py:62 adds no-store for
 *   the private sections only, on the decoded path).
 * - F005: no Python route lists HEAD, so a HEAD request gets 405 with the
 *   methods of the first route the path fits (Starlette answers 405 with the
 *   methods of the first partial match). The same methods name the Allow
 *   header of every 405.
 */

/**
 * The 404 of the web catch-all: FastAPI's body, and Cache-Control only where
 * the first path section is one of the private ones.
 */
function expectCatchAllNotFound(string $path): void
{
    $response = ApiTestCase::request('GET', $path);

    $urlPath = explode('?', $path, 2)[0];
    $section = strtolower(explode('/', ltrim($urlPath, '/'))[0]);
    $private = \in_array($section, ['lists', 'list', 'items', 'photos', 'images', 'events'], true);

    expect($response->status)->toBe(404)
        ->and($response->raw)->toBe('{"detail":"Not Found"}')
        ->and($response->headers['content-type'] ?? null)->toBe('application/json')
        ->and($response->headers['cache-control'] ?? null)->toBe($private ? 'no-store' : null);
}

/** A HEAD request: 405 with the given Allow header and no body, as Starlette answers it. */
function expectHeadRejected(string $path, string $allow, ?string $cacheControl = null): void
{
    $response = ApiTestCase::request('HEAD', $path);

    expect($response->status)->toBe(405)
        ->and($response->raw)->toBe('')
        ->and($response->headers['allow'] ?? null)->toBe($allow)
        ->and($response->headers['content-type'] ?? null)->toBe('application/json')
        ->and($response->headers['cache-control'] ?? null)->toBe($cacheControl);
}

describe('router parity', function (): void {
    describe('trailing slash (F001)', function (): void {
        it('extra: answers 404 Not Found without Cache-Control where the Python API has no no-store (webclient.py:46)', function (): void {
            foreach (['/healthz/', '/privacy/', '/info/', '/words/', '/bundle/', '/docs.json/', '/healthz%2F'] as $path) {
                expectCatchAllNotFound($path);
            }
        });

        it('extra: answers 404 Not Found with Cache-Control no-store for the private sections (webclient.py:62)', function (): void {
            foreach (['/list/', '/events/', '/list/?x=1', '/images/abc.jpg/'] as $path) {
                expectCatchAllNotFound($path);
            }
            // HEAD answers with an empty body, as to every request.
            foreach ([
                ['POST', '/healthz/', '{"detail":"Method Not Allowed"}'],
                ['HEAD', '/items/', ''],
                ['POST', '/lists/', '{"detail":"Method Not Allowed"}'],
                ['PUT', '/healthz%2F', '{"detail":"Method Not Allowed"}'],
            ] as [$method, $path, $body]) {
                $response = ApiTestCase::request($method, $path);
                expect($response->status)->toBe(405)
                    ->and($response->headers['allow'] ?? null)->toBe('GET')
                    ->and($response->raw)->toBe($body);
            }
        });
    });

    describe('HEAD (F005)', function (): void {
        it('extra: answers HEAD like FastAPI, which has no HEAD route: 405 with Allow GET and no body', function (): void {
            expectHeadRejected('/healthz', 'GET');
            expectHeadRejected('/info', 'GET');
            expectHeadRejected('/privacy', 'GET');
            expectHeadRejected('/bundle', 'GET');
            expectHeadRejected('/', 'GET');
            expectHeadRejected('/nonexistent', 'GET');
            expectHeadRejected('/assets/nope.js', 'GET');
        });

        it('extra: names the methods of the first route the path fits, with the no-store of the private sections', function (): void {
            // GET and PATCH both fit /list; the first one (GET) is named, as in app/main.py.
            expectHeadRejected('/list', 'GET', 'no-store');
            expectHeadRejected('/list/', 'GET', 'no-store');
            expectHeadRejected('/events', 'GET', 'no-store');
            expectHeadRejected('/lists', 'POST', 'no-store');
            expectHeadRejected('/items', 'POST', 'no-store');
            expectHeadRejected('/items/1', 'PATCH', 'no-store');
            expectHeadRejected('/items/1/move', 'POST', 'no-store');
            expectHeadRejected('/photos/1', 'PATCH', 'no-store');
            expectHeadRejected('/images/abc.jpg', 'GET', 'no-store');
        });

        it('extra: answers 404 for a path no route fits, the catch-all included', function (): void {
            ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);

            $response = ApiTestCase::request('HEAD', '/nonexistent');
            expect($response->status)->toBe(404)
                ->and($response->raw)->toBe('')
                ->and($response->headers)->not->toHaveKey('allow');
        });
    });

        it('extra: matches the decoded path, as Starlette does: an encoded character names the route of the decoded path', function (): void {
            // /items%2F1 is /items/1 there, so the item route is named, not the web catch-all.
            expectHeadRejected('/items%2F1', 'PATCH', 'no-store');

            $item = ApiTestCase::request('PUT', '/items%2F1');
            expect($item->status)->toBe(405)
                ->and($item->headers['allow'] ?? null)->toBe('PATCH');
        });

    describe('405 Allow (F005)', function (): void {
        it('extra: names the methods of the first route the path fits, not every route that fits', function (): void {
            // DELETE and the GET catch-all fit /items too; FastAPI names POST (app/main.py: items route).
            $items = ApiTestCase::request('PUT', '/items');
            expect($items->status)->toBe(405)
                ->and($items->raw)->toBe('{"detail":"Method Not Allowed"}')
                ->and($items->headers['allow'] ?? null)->toBe('POST')
                ->and($items->headers['cache-control'] ?? null)->toBe('no-store');

            $item = ApiTestCase::request('OPTIONS', '/items/1');
            expect($item->status)->toBe(405)
                ->and($item->raw)->toBe('{"detail":"Method Not Allowed"}')
                ->and($item->headers['allow'] ?? null)->toBe('PATCH')
                ->and($item->headers['cache-control'] ?? null)->toBe('no-store');

            expect(ApiTestCase::request('PATCH', '/lists')->headers['allow'] ?? null)->toBe('POST');
            expect(ApiTestCase::request('DELETE', '/list')->headers['allow'] ?? null)->toBe('GET');
            expect(ApiTestCase::request('POST', '/list')->headers['allow'] ?? null)->toBe('GET');
            expect(ApiTestCase::request('PUT', '/photos/1')->headers['allow'] ?? null)->toBe('PATCH');
            expect(ApiTestCase::request('DELETE', '/items/1/move')->headers['allow'] ?? null)->toBe('POST');
            expect(ApiTestCase::request('PUT', '/items/1/transfer')->headers['allow'] ?? null)->toBe('POST');
        });

        it('extra: answers a method the catch-all does not list with 405 Allow GET, without no-store', function (): void {
            $response = ApiTestCase::request('POST', '/healthz');
            expect($response->status)->toBe(405)
                ->and($response->raw)->toBe('{"detail":"Method Not Allowed"}')
                ->and($response->headers['allow'] ?? null)->toBe('GET')
                ->and($response->headers)->not->toHaveKey('cache-control');

            $web = ApiTestCase::request('POST', '/nonexistent');
            expect($web->status)->toBe(405)
                ->and($web->headers['allow'] ?? null)->toBe('GET')
                ->and($web->headers)->not->toHaveKey('cache-control');
        });

        it('extra: answers a non-GET request with a trailing slash with 405 Allow GET, as the catch-all is GET only', function (): void {
            $response = ApiTestCase::request('POST', '/lists/');
            expect($response->status)->toBe(405)
                ->and($response->raw)->toBe('{"detail":"Method Not Allowed"}')
                ->and($response->headers['allow'] ?? null)->toBe('GET')
                ->and($response->headers['cache-control'] ?? null)->toBe('no-store');
        });
    });
});
