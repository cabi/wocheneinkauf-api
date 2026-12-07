<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;

/*
 * Original README "Lists and codes" and "Share links": a code is the only
 * thing a second device needs. Original README "API": GET /events long-polls
 * until the revision changes and then answers with the new revision.
 */
describe('two devices', function () {
    it('share one list and the second device sees new items through the long poll', function () {
        $code = E2ETestCase::list('devices');
        E2ETestCase::addItem('Milch', $code);

        // Device 2 joins with the code and sees the same list.
        $joined = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);
        E2ETestCase::assertStatusCode($joined, 200);

        $revision = E2ETestCase::revision($joined);

        expect(E2ETestCase::texts($joined))->toBe(['Milch']);

        // Device 2 waits for changes while device 1 adds an item.
        $started = microtime(true);
        [$poll, $added] = E2ETestCase::concurrently([
            ['GET', '/events', ['query' => ['since' => (string) $revision], 'headers' => E2ETestCase::h($code)]],
            ['POST', '/items', ['json' => ['text' => 'Käse'], 'headers' => E2ETestCase::h($code)]],
        ]);
        $elapsed = microtime(true) - $started;

        E2ETestCase::assertStatusCode($added, 200);
        E2ETestCase::assertStatusCode($poll, 200);

        // The long poll answers with the new revision long before its 25 second timeout.
        expect($poll->json)->toBe(['revision' => $revision + 1]);
        expect($elapsed)->toBeLessThan(20);

        $device2 = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($device2, 200);

        expect(E2ETestCase::texts($device2))->toBe(['Milch', 'Käse']);
        expect(E2ETestCase::revision($device2))->toBe($revision + 1);
    });
});
