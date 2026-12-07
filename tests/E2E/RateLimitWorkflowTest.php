<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;
use PHPUnit\Framework\Assert;

/*
 * Original README "Rate limits": a list accepts 120 writes per minute. A client
 * that was offline for a while sends its stored changes in order, one request
 * at a time, and stops at the first 429 (web/src/outbox.ts in the original).
 */
describe('rate limits', function () {
    it('never hits a limit in ordinary use', function () {
        $code = E2ETestCase::list('rate limits');

        for ($i = 0; $i < 20; ++$i) {
            $response = E2ETestCase::request('POST', '/items', ['json' => ['text' => 'Item '.$i], 'headers' => E2ETestCase::h($code)]);

            E2ETestCase::assertStatusCode($response, 200);
        }

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);
        expect(count(E2ETestCase::items($list)))->toBe(20);
    });

    it('cuts off a burst after a long offline period and lets the client continue after Retry-After', function () {
        $code = E2ETestCase::list('rate limits');
        $accepted = 0;
        $limited = null;

        // The client stored 260 changes offline. The writes bucket holds 120 and refills 2 per second,
        // so the burst is cut off even when the device sends only 4 changes per second.
        while ($accepted < 260 && null === $limited) {
            $response = E2ETestCase::request('POST', '/items', ['json' => ['text' => 'Item '.$accepted], 'headers' => E2ETestCase::h($code)]);

            if (429 === $response->status) {
                $limited = $response;

                continue;
            }

            E2ETestCase::assertStatusCode($response, 200);
            ++$accepted;
        }

        expect($accepted)->toBeGreaterThan(0);

        if (null === $limited) {
            Assert::fail('260 writes in a row were all accepted, but the writes bucket holds 120 and refills 2 per second');
        }

        // The refusal says how long to wait, and the wait is a matter of seconds.
        expect($limited->json)->toBe(['detail' => 'rate_limited']);
        expect($limited->headers['retry-after'] ?? null)->toMatch('/^[1-9][0-9]*$/');

        $wait = (int) ($limited->headers['retry-after'] ?? '0');

        expect($wait)->toBeLessThanOrEqual(60);

        // After the wait the client sends the refused change again and goes on.
        sleep($wait);

        $retry = E2ETestCase::request('POST', '/items', ['json' => ['text' => 'Nachtrag'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($retry, 200);
        expect(E2ETestCase::created($retry)[0]['text'])->toBe('Nachtrag');
    });

    /*
     * PHP only, no Python twin to run: the original server answers from one
     * single-threaded process, php-fpm workers run in parallel, so the port
     * takes every bucket under a database lock (src/RateLimit/BucketLock.php).
     * The case needs a server whose writes limit is below its number of
     * workers; the limit is given in WOCHENEINKAUF_E2E_WRITE_LIMIT
     * (docs/08-deployment.md, section 3).
     */
    it('extra: holds the writes limit for requests that arrive in parallel', function (): void {
        $limit = (int) getenv('WOCHENEINKAUF_E2E_WRITE_LIMIT');

        if ($limit < 1 || $limit > 7) {
            Assert::markTestSkipped('Set WOCHENEINKAUF_E2E_WRITE_LIMIT to the writes limit of a server configured below 8 per minute (docs/08-deployment.md, section 3)');
        }

        // A list nobody has written to, so its bucket is full.
        $code = E2ETestCase::list('parallel writes');
        $requests = [];

        for ($i = 0; $i < 8; ++$i) {
            $requests[] = ['POST', '/items', ['json' => ['text' => 'Item '.$i], 'headers' => E2ETestCase::h($code)]];
        }

        $start = microtime(true);
        $responses = E2ETestCase::concurrently($requests);
        $elapsed = microtime(true) - $start;

        $statuses = array_map(static fn ($response): int => $response->status, $responses);
        $accepted = count(array_keys($statuses, 200, true));
        $refused = count(array_keys($statuses, 429, true));

        // Exactly the limit gets through; the refill during the burst is below one token at this rate.
        expect($accepted)->toBe($limit)
            ->and($refused)->toBe(8 - $limit)
            ->and($elapsed)->toBeLessThan(5.0);
    });
});
