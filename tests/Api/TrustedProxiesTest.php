<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;

/*
 * The client address behind a proxy, from app/main.py:223-227: client_ip()
 * uses request.client.host, which uvicorn --proxy-headers fills from
 * X-Forwarded-For when the caller is listed in FORWARDED_ALLOW_IPS (TRUSTED_PROXIES
 * here). The not_found bucket is keyed by that address, so two clients behind
 * the same proxy have a bucket each.
 */
describe('trusted proxies', function (): void {
    beforeEach(function (): void {
        // Kernel::boot sets the static list only for a non-empty TRUSTED_PROXIES,
        // so a test that trusts proxies would otherwise leak into the next one.
        Request::setTrustedProxies([], 0);
    });

    it('a proxy listed in TRUSTED_PROXIES: X-Forwarded-For names the client of the not_found bucket', function (): void {
        ApiTestCase::withEnv(['TRUSTED_PROXIES' => '10.0.0.0/8', 'WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '1']);
        $server = ['REMOTE_ADDR' => '10.0.0.1'];

        $first = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00') + ['X-Forwarded-For' => '203.0.113.5'], 'server' => $server]);
        ApiTestCase::assertStatusCode($first, 404);
        ApiTestCase::assertDetail($first, 'list_not_found');

        $other = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00') + ['X-Forwarded-For' => '203.0.113.6'], 'server' => $server]);
        ApiTestCase::assertStatusCode($other, 404);
        ApiTestCase::assertDetail($other, 'list_not_found');

        $limited = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00') + ['X-Forwarded-For' => '203.0.113.5'], 'server' => $server]);
        ApiTestCase::assertStatusCode($limited, 429);
        ApiTestCase::assertDetail($limited, 'rate_limited');
    });

    it('an empty TRUSTED_PROXIES: X-Forwarded-For is ignored', function (): void {
        ApiTestCase::withEnv(['TRUSTED_PROXIES' => '', 'WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '1']);
        $server = ['REMOTE_ADDR' => '10.0.0.1'];

        $first = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00') + ['X-Forwarded-For' => '203.0.113.5'], 'server' => $server]);
        ApiTestCase::assertStatusCode($first, 404);
        ApiTestCase::assertDetail($first, 'list_not_found');

        $limited = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00') + ['X-Forwarded-For' => '203.0.113.6'], 'server' => $server]);
        ApiTestCase::assertStatusCode($limited, 429);
        ApiTestCase::assertDetail($limited, 'rate_limited');
    });
});
