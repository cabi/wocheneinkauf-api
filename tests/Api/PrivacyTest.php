<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

/*
 * Ports of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_privacy_text (test_api.py:105)
 */

describe('test_api.py', function (): void {
    it('test_privacy_text — the privacy notice is served in German and English', function (): void {
        $german = ApiTestCase::request('GET', '/privacy', ['query' => ['lang' => 'de']]);
        ApiTestCase::assertStatusCode($german, 200);

        expect($german->headers['content-type'] ?? null)->toBe('text/markdown; charset=utf-8');
        expect($german->raw)->toContain('Jane Doe', 'Datenschutz');
        expect($german->raw)->not->toContain('{{');

        $english = ApiTestCase::request('GET', '/privacy', ['query' => ['lang' => 'en']]);
        expect($english->raw)->toContain('Privacy');

        $byHeader = ApiTestCase::request('GET', '/privacy', ['headers' => ['Accept-Language' => 'de-DE,de;q=0.9']]);
        expect($byHeader->raw)->toBe($german->raw);
    });

    it('extra: a repeated lang parameter ("?lang[]=de") is ignored and Accept-Language decides, as in FastAPI (app/main.py)', function (): void {
        $german = ApiTestCase::request('GET', '/privacy', ['query' => ['lang' => 'de']]);
        ApiTestCase::assertStatusCode($german, 200);

        // FastAPI reads a list-valued "lang" as None (app/main.py: the lang parameter is a str), so the header picks.
        $byHeader = ApiTestCase::request('GET', '/privacy?lang[]=de', ['headers' => ['Accept-Language' => 'en']]);
        ApiTestCase::assertStatusCode($byHeader, 200);
        expect($byHeader->raw)->toContain('Privacy');

        $germanHeader = ApiTestCase::request('GET', '/privacy?lang[]=de', ['headers' => ['Accept-Language' => 'de']]);
        ApiTestCase::assertStatusCode($germanHeader, 200);
        expect($germanHeader->raw)->toBe($german->raw);

        $noHeader = ApiTestCase::request('GET', '/privacy?lang[]=de');
        ApiTestCase::assertStatusCode($noHeader, 200);
        expect($noHeader->raw)->toContain('Privacy');
    });
});
