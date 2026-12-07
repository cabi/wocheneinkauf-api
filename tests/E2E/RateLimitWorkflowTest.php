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
});
