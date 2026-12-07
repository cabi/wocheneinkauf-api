<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;

describe('first start', function () {
    /*
     * Original README "Setup": /healthz tells the container orchestration
     * that the app is ready.
     */
    it('answers /healthz with ok', function () {
        $response = E2ETestCase::request('GET', '/healthz');

        E2ETestCase::assertStatusCode($response, 200);
        expect($response->json)->toBe(['ok' => true]);
    });

    /*
     * Original README "API": GET /info returns version, api_url, share_url,
     * privacy and words_hash; GET /words returns the word list and its hash.
     */
    it('tells the app its version, URLs and word list hash', function () {
        $info = E2ETestCase::request('GET', '/info');

        E2ETestCase::assertStatusCode($info, 200);
        expect(array_keys($info->json))->toBe(['version', 'api_url', 'share_url', 'privacy', 'words_hash']);
        expect(E2ETestCase::strVal($info->json['version']))->not->toBe('');

        $wordsHash = E2ETestCase::strVal($info->json['words_hash']);

        expect($wordsHash)->toMatch('/^[0-9a-f]{16}$/');

        $words = E2ETestCase::request('GET', '/words');

        E2ETestCase::assertStatusCode($words, 200);
        expect($words->json['hash'])->toBe($wordsHash);

        $emojiByWord = [];

        foreach (E2ETestCase::rows($words->json['words']) as $entry) {
            $emojiByWord[E2ETestCase::strVal($entry['word'])] = $entry['emoji'];
        }

        expect($emojiByWord['Tomaten'])->toBe('🍅');
        expect($emojiByWord['Käse'])->toBe('🧀');
        expect(count($emojiByWord))->toBe(count(array_unique(array_map('strtolower', array_keys($emojiByWord)))));
    });

    /*
     * Original README "Privacy": GET /privacy serves the notice as markdown
     * in the language of ?lang= or Accept-Language, or 404 when it is off.
     */
    it('shows the privacy notice in the chosen language', function () {
        $info = E2ETestCase::request('GET', '/info');

        E2ETestCase::assertStatusCode($info, 200);

        if (null === $info->json['privacy']) {
            $off = E2ETestCase::request('GET', '/privacy');

            E2ETestCase::assertStatusCode($off, 404);
            E2ETestCase::assertDetail($off, 'privacy notice disabled');

            return;
        }

        $german = E2ETestCase::request('GET', '/privacy', ['query' => ['lang' => 'de']]);
        $english = E2ETestCase::request('GET', '/privacy', ['query' => ['lang' => 'en']]);
        $byHeader = E2ETestCase::request('GET', '/privacy', ['headers' => ['Accept-Language' => 'de-DE,de;q=0.9']]);

        // An unknown language falls back to the Accept-Language header.
        $unknown = E2ETestCase::request('GET', '/privacy', ['query' => ['lang' => 'fr'], 'headers' => ['Accept-Language' => 'de']]);

        foreach ([$german, $english, $byHeader, $unknown] as $response) {
            E2ETestCase::assertStatusCode($response, 200);
            expect($response->headers['content-type'] ?? null)->toBe('text/markdown; charset=utf-8');
            expect($response->headers['vary'] ?? null)->toBe('Accept-Language');
        }

        expect($german->raw)->toContain('Datenschutz');
        expect($english->raw)->toContain('Privacy');
        expect($byHeader->raw)->toBe($german->raw);
        expect($unknown->raw)->toBe($german->raw);
    });
});
