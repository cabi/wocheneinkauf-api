<?php

declare(strict_types=1);

use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_bundles.py (wocheneinkauf-api-docker):
 *
 * - test_store_bundle_roundtrip_and_expiry (test_bundles.py:44)
 * - test_list_names_returns_only_existing (test_bundles.py:51)
 * - test_delete_expired_removes_old_bundles (test_bundles.py:57)
 * - test_create_and_get_bundle (test_bundles.py:75)
 * - test_bundle_codes_are_normalized_and_deduplicated (test_bundles.py:86)
 * - test_bundle_size_limits (test_bundles.py:94)
 * - test_bundle_with_unknown_code_is_refused (test_bundles.py:102)
 * - test_deleted_list_is_left_out_and_empty_bundle_is_gone (test_bundles.py:109)
 * - test_unknown_bundle (test_bundles.py:122)
 * - test_expired_bundle (test_bundles.py:128)
 * - test_database_holds_neither_codes_nor_token (test_bundles.py:139)
 * - test_bundle_does_not_touch_last_access (test_bundles.py:151)
 * - test_rate_limit_bundles (test_bundles.py:162)
 * - test_not_found_limit_covers_bundle_misses (test_bundles.py:170)
 *
 * The cipher tests of the same file (lines 18 to 39) are in tests/Unit/BundleCipherTest.php.
 *
 * The three store tests talk to `App\Store\Store` from the container, with the
 * method names of app/store.py: createBundle(), findBundle(), createList(),
 * listNames(), deleteExpired(). The class does not exist yet, so
 * BundlesTestHelpers refers to it by name and the tests fail on an assertion.
 * The Python tests call `codes.generate()` for unknown codes; the port has
 * randomCode() for that, so these tests do not depend on App\Codes.
 */

final class BundlesTestHelpers
{
    public const STORE = 'App\Store\Store';

    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    public const NOW = 1_800_000_000;
    public const DAY = 86_400;

    /** The store service of the test container. */
    public static function store(): object
    {
        expect(class_exists(self::STORE))->toBeTrue(self::STORE.' does not exist yet');
        $store = BundlesTestHelpers::service(self::STORE);

        return $store;
    }

    /** A service of the test container, by its id. */
    public static function service(string $id): object
    {
        return ApiTestCase::serviceContainer()->get($id);
    }

    /** Calls a store method and returns its result. */
    public static function call(object $store, string $method, mixed ...$args): mixed
    {
        $callback = [$store, $method];
        Assert::assertTrue(is_callable($callback), self::STORE."::$method() does not exist");

        return call_user_func_array($callback, $args);
    }

    /**
     * `make_bundle` of test_bundles.py: creates one list per name and bundles them.
     *
     * @param list<string> $names
     *
     * @return array{list<string>, string} the list codes and the bundle token
     */
    public static function makeBundle(array $names): array
    {
        $listCodes = [];
        foreach ($names as $name) {
            $listCodes[] = ApiTestCase::createList($name);
        }

        $response = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => $listCodes]]);
        ApiTestCase::assertStatusCode($response, 201);
        $token = $response->json['token'] ?? null;
        Assert::assertIsString($token, 'POST /bundles did not return a token');

        return [$listCodes, $token];
    }

    /**
     * The list names of a GET /bundle body, in order.
     *
     * @return list<mixed>
     */
    public static function names(ApiResponse $response): array
    {
        $lists = $response->json['lists'] ?? null;
        Assert::assertIsArray($lists, 'the /bundle body has no lists');

        return array_column($lists, 'name');
    }

    /** A random list code in grouped form (`codes.generate()` of app/codes.py). */
    public static function randomCode(): string
    {
        $symbols = [];
        for ($i = 0; $i < 26; $i++) {
            $symbols[] = self::ALPHABET[random_int(0, 31)];
        }

        return implode('-', str_split(implode('', $symbols), 4));
    }
}

describe('test_bundles.py', function (): void {
    it('test_store_bundle_roundtrip_and_expiry — a stored bundle is found until it expires', function (): void {
        $store = BundlesTestHelpers::store();
        $now = BundlesTestHelpers::NOW;
        $day = BundlesTestHelpers::DAY;

        BundlesTestHelpers::call($store, 'createBundle', 'h1', 'payload', $now, $now + 7 * $day);
        expect(BundlesTestHelpers::call($store, 'findBundle', 'h1', $now))->toBe('payload')
            ->and(BundlesTestHelpers::call($store, 'findBundle', 'h1', $now + 7 * $day))->toBeNull()
            ->and(BundlesTestHelpers::call($store, 'findBundle', 'other', $now))->toBeNull();
    });

    it('test_list_names_returns_only_existing — list names are looked up by key hash and missing keys are skipped', function (): void {
        $store = BundlesTestHelpers::store();

        // `codes.hash_code()` is the SHA-256 of the normalized code.
        $key = hash('sha256', str_replace('-', '', BundlesTestHelpers::randomCode()));
        BundlesTestHelpers::call($store, 'createList', $key, 'Food', BundlesTestHelpers::NOW);

        expect(BundlesTestHelpers::call($store, 'listNames', [$key, 'missing']))->toBe([$key => 'Food']);
    });

    it('test_delete_expired_removes_old_bundles — cleanup drops expired bundles and keeps the rest', function (): void {
        $store = BundlesTestHelpers::store();
        $now = BundlesTestHelpers::NOW;
        $day = BundlesTestHelpers::DAY;

        BundlesTestHelpers::call($store, 'createBundle', 'old', 'x', $now - 8 * $day, $now - $day);
        BundlesTestHelpers::call($store, 'createBundle', 'new', 'y', $now, $now + $day);
        BundlesTestHelpers::call($store, 'deleteExpired', $now, 30, 90);

        expect(BundlesTestHelpers::call($store, 'findBundle', 'new', $now))->toBe('y')
            ->and(BundlesTestHelpers::call($store, 'findBundle', 'old', $now - 2 * $day))->toBeNull();
    });

    it('test_create_and_get_bundle — POST /bundles returns a token that GET /bundle resolves to the lists', function (): void {
        [$listCodes, $token] = BundlesTestHelpers::makeBundle(['Food', 'Clothes']);

        expect($token)->toHaveLength(26)
            ->toMatch('/^[0-9a-hjkmnp-tv-z]{26}$/');

        $response = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle(strtoupper($token))]);
        ApiTestCase::assertStatusCode($response, 200);
        expect(array_keys($response->json))->toBe(['lists']);
        Assert::assertIsArray($response->json['lists'] ?? null, 'lists is missing');

        // Python compares dicts: the key order inside a row is irrelevant, the types are not.
        $rows = [];
        foreach ($response->json['lists'] as $row) {
            Assert::assertIsArray($row);
            $rows[] = ['code' => $row['code'] ?? null, 'name' => $row['name'] ?? null];
        }
        expect($rows)->toBe([
            ['code' => $listCodes[0], 'name' => 'Food'],
            ['code' => $listCodes[1], 'name' => 'Clothes'],
        ]);
    });

    it('test_bundle_codes_are_normalized_and_deduplicated — a bundle holds each list once, whatever code form was sent', function (): void {
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');

        $response = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [strtoupper($a), str_replace('-', '', $a), $b]]]);
        $token = $response->json['token'] ?? null;
        Assert::assertIsString($token, 'POST /bundles did not return a token');

        $bundle = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);
        expect(BundlesTestHelpers::names($bundle))->toBe(['A', 'B']);
    });

    it('test_bundle_size_limits — a bundle needs two to twenty lists', function (): void {
        foreach ([1, 21] as $count) {
            $codes = [];
            for ($i = 0; $i < $count; $i++) {
                $codes[] = BundlesTestHelpers::randomCode();
            }

            $response = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => $codes]]);
            ApiTestCase::assertStatusCode($response, 422);
            expect($response->json)->toBe(['detail' => 'bundle_size']);
        }
    });

    it('test_bundle_with_unknown_code_is_refused — one unknown list code refuses the whole bundle', function (): void {
        $a = ApiTestCase::createList('A');

        $response = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, BundlesTestHelpers::randomCode()]]]);
        ApiTestCase::assertStatusCode($response, 404);
        expect($response->json)->toBe(['detail' => 'list_not_found']);
    });

    it('test_deleted_list_is_left_out_and_empty_bundle_is_gone — a bundle loses deleted lists and vanishes when empty', function (): void {
        [, $token] = BundlesTestHelpers::makeBundle(['Food', 'Clothes']);
        $connection = ApiTestCase::secondConnection();

        $connection->executeStatement("DELETE FROM lists WHERE name = 'Food'");
        $bundle = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);
        expect(BundlesTestHelpers::names($bundle))->toBe(['Clothes']);

        $connection->executeStatement('DELETE FROM lists');
        $gone = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);
        ApiTestCase::assertStatusCode($gone, 404);
        expect($gone->json)->toBe(['detail' => 'bundle_not_found']);
    });

    it('test_unknown_bundle — a missing, unknown or malformed bundle token answers 404', function (): void {
        foreach ([[], ApiTestCase::bundle('nope'), ApiTestCase::bundle(BundlesTestHelpers::randomCode())] as $headers) {
            $response = ApiTestCase::request('GET', '/bundle', ['headers' => $headers]);
            ApiTestCase::assertStatusCode($response, 404);
            expect($response->json)->toBe(['detail' => 'bundle_not_found']);
        }
    });

    it('test_expired_bundle — a bundle is gone after its bundle days', function (): void {
        [, $token] = BundlesTestHelpers::makeBundle(['A', 'B']);

        $later = new DateTimeImmutable('@'.(time() + 7 * BundlesTestHelpers::DAY + 1));
        ApiTestCase::mockTime($later);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]), 404);
    });

    it('test_database_holds_neither_codes_nor_token — the bundles table stores no readable code or token', function (): void {
        [$listCodes, $token] = BundlesTestHelpers::makeBundle(['A', 'B']);

        $row = ApiTestCase::secondConnection()->fetchAssociative('SELECT token_hash, payload FROM bundles');
        $tokenHash = $row['token_hash'] ?? null;
        $payload = $row['payload'] ?? null;
        Assert::assertIsString($tokenHash, 'token_hash is not a string');
        Assert::assertIsString($payload, 'payload is not a string');

        $blob = $tokenHash.$payload;
        expect($blob)->not->toContain($token);

        foreach ($listCodes as $code) {
            expect($blob)->not->toContain(str_replace('-', '', $code));
        }
    });

    it('test_bundle_does_not_touch_last_access — reading a bundle leaves last_access_at alone', function (): void {
        [, $token] = BundlesTestHelpers::makeBundle(['A', 'B']);
        $connection = ApiTestCase::secondConnection();

        $connection->executeStatement('UPDATE lists SET last_access_at = 1');
        ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);

        expect($connection->fetchFirstColumn('SELECT DISTINCT last_access_at FROM lists'))->toBe([1]);
    });

    it('test_rate_limit_bundles — the bundle rate limit answers 429 with Retry-After', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_BUNDLES_PER_HOUR' => '1']);
        $listCodes = [ApiTestCase::createList('A'), ApiTestCase::createList('B')];

        $first = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => $listCodes]]);
        ApiTestCase::assertStatusCode($first, 201);

        $second = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => $listCodes]]);
        ApiTestCase::assertStatusCode($second, 429);
        expect($second->headers)->toHaveKey('retry-after');
    });

    it('test_not_found_limit_covers_bundle_misses — unknown bundles count against the not-found rate limit', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '1']);

        $miss = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle(BundlesTestHelpers::randomCode())]);
        ApiTestCase::assertStatusCode($miss, 404);

        $limited = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle(BundlesTestHelpers::randomCode())]);
        ApiTestCase::assertStatusCode($limited, 429);
    });

    it('extra: bundle responses carry Cache-Control: no-store', function (): void {
        [$listCodes] = BundlesTestHelpers::makeBundle(['C', 'D']);
        [, $token] = BundlesTestHelpers::makeBundle(['A', 'B']);

        $created = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => $listCodes]]);
        ApiTestCase::assertStatusCode($created, 201);
        $read = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);
        ApiTestCase::assertStatusCode($read, 200);

        expect($created->headers['cache-control'] ?? null)->toBe('no-store')
            ->and($read->headers['cache-control'] ?? null)->toBe('no-store');
    });
});
