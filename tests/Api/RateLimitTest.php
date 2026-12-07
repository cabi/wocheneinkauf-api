<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use Symfony\Component\Clock\Clock;

/*
 * Ports of the rate limit tests of the Python suite (wocheneinkauf-api-docker):
 *
 * test_api.py:
 * - test_rate_limit_create (test_api.py:635)
 * - test_rate_limit_create_per_day (test_api.py:645)
 * - test_rate_limit_not_found_limits_only_misses (test_api.py:652)
 * - test_rate_limit_writes_and_photos (test_api.py:666)
 * - test_invalid_json_body (test_api.py:710)
 * test_bundles.py:
 * - test_rate_limit_bundles (test_bundles.py:162)
 * - test_not_found_limit_covers_bundle_misses (test_bundles.py:170)
 *
 * "docs/01-spec.md" (section "Rate limits") has no Python twin: those tests run with the
 * default limits (create_hour 10/h and create_day 30/day per IP, writes 120/min per list,
 * photos 30/h per list, not_found 30/min per IP, bundles 30/h per IP) and move time with
 * mockTime(). The `rate_buckets` table is emptied before every test.
 *
 * Expected state: red, because the routes do not exist yet.
 */

final class RateLimitTestHelpers
{
    /** Well-formed codes of lists that do not exist. */
    public const UNKNOWN_1 = '0000-0000-0000-0000-0000-00';
    public const UNKNOWN_2 = 'zzzz-zzzz-zzzz-zzzz-zzzz-zz';
    public const UNKNOWN_3 = '7777-7777-7777-7777-7777-77';

    /** @return array<string, string> */
    public static function unknown(string $code): array
    {
        return ApiTestCase::h($code);
    }

    /** A header by name, whatever its case in the response. */
    public static function header(ApiResponse $response, string $name): ?string
    {
        foreach ($response->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Asserts a 429 {"detail": "rate_limited"} with an integer Retry-After and returns the seconds.
     */
    public static function rateLimited(ApiResponse $response): int
    {
        ApiTestCase::assertStatusCode($response, 429);
        expect($response->json)->toBe(['detail' => 'rate_limited']);

        $retryAfter = self::header($response, 'Retry-After');
        ApiTestCase::assertNotNull($retryAfter, 'A 429 must carry Retry-After');
        ApiTestCase::assertMatchesRegularExpression('/^\d+$/', $retryAfter);

        return (int) $retryAfter;
    }

    /** POST /lists {"name": …}. */
    public static function create(string $name): ApiResponse
    {
        return ApiTestCase::request('POST', '/lists', ['json' => ['name' => $name]]);
    }

    /** POST /bundles {"codes": […]} with two lists, like test_bundles.py make_bundle(). */
    public static function bundle(string $a, string $b): ApiResponse
    {
        return ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]);
    }

    /** GET /bundle with a token header. */
    public static function getBundle(string $token): ApiResponse
    {
        return ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);
    }
}

describe('test_api.py', function (): void {
    it('test_rate_limit_create — a third list within the hour is refused with 429 rate_limited and Retry-After', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_CREATE_PER_HOUR' => '2']);
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        ApiTestCase::createList();
        ApiTestCase::createList();

        $response = RateLimitTestHelpers::create('x');

        expect(RateLimitTestHelpers::rateLimited($response))->toBeGreaterThanOrEqual(1);
    });

    it('test_rate_limit_create_per_day — the daily create bucket refuses a second list when the hourly one is off', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_CREATE_PER_HOUR' => '0', 'WOCHENEINKAUF_RATE_CREATE_PER_DAY' => '1']);
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        ApiTestCase::createList();

        $response = RateLimitTestHelpers::create('x');

        expect(RateLimitTestHelpers::rateLimited($response))->toBeGreaterThanOrEqual(1);
    });

    it('test_rate_limit_not_found_limits_only_misses — hits on an existing list do not use up the not_found bucket', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '2']);
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $code = ApiTestCase::createList();

        foreach ([RateLimitTestHelpers::UNKNOWN_1, RateLimitTestHelpers::UNKNOWN_2] as $unknown) {
            ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => RateLimitTestHelpers::unknown($unknown)]), 404);
        }

        $limited = ApiTestCase::request('GET', '/list', ['headers' => RateLimitTestHelpers::unknown(RateLimitTestHelpers::UNKNOWN_3)]);
        expect(RateLimitTestHelpers::rateLimited($limited))->toBeGreaterThanOrEqual(1);

        for ($i = 0; $i < 3; ++$i) {
            ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);
        }

        // no header is a miss too
        $limited = ApiTestCase::request('GET', '/list');
        expect(RateLimitTestHelpers::rateLimited($limited))->toBeGreaterThanOrEqual(1);
    });

    it('test_rate_limit_writes_and_photos — writes and photos have separate buckets, keyed by list', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_WRITES_PER_MINUTE' => '3', 'WOCHENEINKAUF_RATE_PHOTOS_PER_HOUR' => '1']);
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');

        ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $a);
        ApiTestCase::assertStatusCode(ApiTestCase::request('POST', '/photos', ['headers' => ApiTestCase::h($a), 'raw' => ApiTestCase::JPEG]), 429);

        ApiTestCase::assertStatusCode(ApiTestCase::request('PATCH', '/list', ['headers' => ApiTestCase::h($a), 'json' => ['name' => 'y']]), 200);

        ApiTestCase::assertStatusCode(ApiTestCase::request('POST', '/items', ['headers' => ApiTestCase::h($a), 'json' => ['text' => 'z']]), 429);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($a)]), 200);

        ApiTestCase::assertStatusCode(ApiTestCase::request('POST', '/items', ['headers' => ApiTestCase::h($b), 'json' => ['text' => 'z']]), 200);
    });

    it('test_invalid_json_body — a body that is not JSON is a 422 with a detail', function (): void {
        $response = ApiTestCase::request('POST', '/lists', ['raw' => '{', 'headers' => ['Content-Type' => 'application/json']]);

        ApiTestCase::assertStatusCode($response, 422);
        ApiTestCase::assertNotEmpty($response->json['detail'] ?? null);
    });
});

describe('test_bundles.py', function (): void {
    it('test_rate_limit_bundles — a second bundle within the hour is refused with 429 and Retry-After', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_BUNDLES_PER_HOUR' => '1']);
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');

        $response = RateLimitTestHelpers::bundle($a, $b);
        ApiTestCase::assertStatusCode($response, 201);

        $limited = RateLimitTestHelpers::bundle($a, $b);
        ApiTestCase::assertStatusCode($limited, 429);
        expect(RateLimitTestHelpers::header($limited, 'Retry-After'))->not->toBeNull();
    });

    it('test_not_found_limit_covers_bundle_misses — an unknown bundle token uses the not_found bucket', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '1']);
        ApiTestCase::mockTime('2022-01-01 12:00:00');

        ApiTestCase::assertStatusCode(RateLimitTestHelpers::getBundle(RateLimitTestHelpers::UNKNOWN_1), 404);
        ApiTestCase::assertStatusCode(RateLimitTestHelpers::getBundle(RateLimitTestHelpers::UNKNOWN_1), 429);
    });
});

describe('docs/01-spec.md rate limits', function (): void {
    it('create_hour — ten lists per IP and hour, then 429 with Retry-After 360', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        for ($i = 0; $i < 10; ++$i) {
            ApiTestCase::createList(sprintf('List %d', $i));
        }

        // 0 tokens left, 10 per 3600 s: 360 s until the next one
        expect(RateLimitTestHelpers::rateLimited(RateLimitTestHelpers::create('Eleven')))->toBe(360);

        Clock::get()->sleep(3600);
        ApiTestCase::createList('Later');
    });

    it('create_day — thirty lists per IP and day, filled up over time', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');

        // one token of the hourly bucket every 360 s; the daily bucket takes 30 at once and refills
        $created = 0;
        $retryAfter = null;
        for ($i = 0; $i < 40; ++$i) {
            if ($i >= 10) {
                Clock::get()->sleep(360);
            }

            $response = RateLimitTestHelpers::create(sprintf('List %d', $i));
            if ($response->status === 429) {
                $retryAfter = RateLimitTestHelpers::rateLimited($response);
                break;
            }

            ApiTestCase::assertStatusCode($response, 201);
            ++$created;
        }

        // 30 at once, plus the refill of the 20 waits (0.125 tokens each): two more
        expect($created)->toBe(32)
            ->and($retryAfter)->toBeGreaterThanOrEqual(360)
            ->and($retryAfter)->toBeLessThanOrEqual(361);
    });

    it('not_found — thirty misses per IP and minute count misses only', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $code = ApiTestCase::createList();

        for ($i = 0; $i < 30; ++$i) {
            ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => RateLimitTestHelpers::unknown(RateLimitTestHelpers::UNKNOWN_1)]), 404);
        }

        // 30 per 60 s: 2 s until the next token
        expect(RateLimitTestHelpers::rateLimited(ApiTestCase::request('GET', '/list', ['headers' => RateLimitTestHelpers::unknown(RateLimitTestHelpers::UNKNOWN_1)])))->toBe(2);

        // a hit never uses up the bucket
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);

        Clock::get()->sleep(2);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => RateLimitTestHelpers::unknown(RateLimitTestHelpers::UNKNOWN_1)]), 404);
    });

    it('writes — 120 writes per list and minute; reads and other lists are not affected', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');

        for ($i = 0; $i < 120; ++$i) {
            ApiTestCase::addItem(sprintf('item %d', $i), $a);
        }

        // 2 tokens per second: half a token, rounded up to a second
        expect(RateLimitTestHelpers::rateLimited(ApiTestCase::request('POST', '/items', ['headers' => ApiTestCase::h($a), 'json' => ['text' => 'one too many']])))->toBe(1);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($a)]), 200);
        ApiTestCase::addItem('other list', $b);

        Clock::get()->sleep(1);
        ApiTestCase::addItem('after a second', $a);
    });

    it('photos — thirty uploads per list and hour', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $code = ApiTestCase::createList();

        for ($i = 0; $i < 30; ++$i) {
            ApiTestCase::uploadPhoto(ApiTestCase::JPEG . str_repeat("\0", $i), $code);
        }

        // 30 per 3600 s: 120 s until the next token
        $limited = ApiTestCase::request('POST', '/photos', ['headers' => ApiTestCase::h($code), 'raw' => ApiTestCase::JPEG . str_repeat("\0", 31)]);
        expect(RateLimitTestHelpers::rateLimited($limited))->toBe(120);

        Clock::get()->sleep(120);
        ApiTestCase::uploadPhoto(ApiTestCase::JPEG . str_repeat("\0", 32), $code);
    });

    it('bundles — thirty bundles per IP and hour', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');

        for ($i = 0; $i < 30; ++$i) {
            ApiTestCase::assertStatusCode(RateLimitTestHelpers::bundle($a, $b), 201);
        }

        expect(RateLimitTestHelpers::rateLimited(RateLimitTestHelpers::bundle($a, $b)))->toBe(120);

        Clock::get()->sleep(120);
        ApiTestCase::assertStatusCode(RateLimitTestHelpers::bundle($a, $b), 201);
    });
});
