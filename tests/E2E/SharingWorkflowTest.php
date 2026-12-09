<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;
use App\Tests\E2E\WebPassword;

describe('sharing', function () {
    /*
     * web/e2e/share.spec.ts and original README "Share links": several lists
     * travel in one bundle link (#b<token>); README "API": POST /bundles
     * creates the token, GET /bundle lists the lists of the bundle.
     */
    it('fetches a bundle of two lists with the bundle token', function () {
        $nameA = 'A '.bin2hex(random_bytes(4));
        $nameB = 'B '.bin2hex(random_bytes(4));
        $a = E2ETestCase::list('bundle a');
        $b = E2ETestCase::list('bundle b');

        foreach ([[$a, $nameA], [$b, $nameB]] as [$code, $name]) {
            $renamed = E2ETestCase::request('PATCH', '/list', ['json' => ['name' => $name], 'headers' => E2ETestCase::h($code)]);

            E2ETestCase::assertStatusCode($renamed, 200);
        }

        E2ETestCase::addItem('Tomaten', $a);
        E2ETestCase::addItem('Käse', $b);

        $created = E2ETestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]);
        $created = E2ETestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]);

        E2ETestCase::assertStatusCode($created, 201);
        $token = E2ETestCase::strVal($created->json['token'] ?? null);
        expect(array_keys($created->json))->toBe(['token']);
        expect($token)->toMatch('/^[0-9a-z]{26}$/');

        $bundle = E2ETestCase::request('GET', '/bundle', ['headers' => E2ETestCase::bundle($token)]);

        E2ETestCase::assertStatusCode($bundle, 200);
        expect(array_keys($bundle->json))->toBe(['lists']);
        expect(array_map(static fn (array $list): array => [$list['code'], $list['name']], E2ETestCase::rows($bundle->json['lists'])))->toBe([
            [$a, $nameA],
            [$b, $nameB],
        ]);

        // The lists of a bundle are ordinary lists: each one loads with its code.
        foreach ([$a, $b] as $code) {
            $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

            E2ETestCase::assertStatusCode($list, 200);
        }

        $unknown = E2ETestCase::request('GET', '/bundle', ['headers' => E2ETestCase::bundle(str_repeat('0', 26))]);

        E2ETestCase::assertStatusCode($unknown, 404);
        E2ETestCase::assertDetail($unknown, 'bundle_not_found');
    });

    /*
     * Original README "Share links": an invitation link opens the web shell
     * with the code in the fragment. README "API": the shell sets the
     * security headers.
     */
    it('serves the web shell for a share link', function () {
        $info = E2ETestCase::request('GET', '/info');
        E2ETestCase::assertStatusCode($info, 200);

        $shareUrl = $info->json['share_url'] ?? null;

        // The share link is <share base>/#<code>: the browser loads the shell, the fragment stays in the browser.
        $base = \is_string($shareUrl) && '' !== $shareUrl ? (preg_replace('/[#?].*$/', '', $shareUrl) ?? $shareUrl) : E2ETestCase::baseUrl();

        // A browser follows redirects when it opens the link.
        $shell = E2ETestCase::request('GET', rtrim($base, '/').'/', ['maxRedirects' => 5] + WebPassword::auth());

        // The original answers 503 when the web client is not built; the shell is HTML either way.
        expect($shell->status)->toBeIn([200, 503]);
        expect($shell->headers['content-type'] ?? null)->toStartWith('text/html');
        expect($shell->raw)->toContain('Wocheneinkauf');
        expect($shell->headers['content-security-policy'] ?? null)->not->toBeNull();
        expect($shell->headers['referrer-policy'] ?? null)->toBe('no-referrer');
        expect($shell->headers['x-content-type-options'] ?? null)->toBe('nosniff');
    });
});
