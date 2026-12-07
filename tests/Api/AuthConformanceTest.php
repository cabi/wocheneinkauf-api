<?php

declare(strict_types=1);

use App\Tests\ApiResponse;
use App\Tests\ApiTestCase;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\DatePoint;

/*
 * Auth conformance. This file has no Python twin: it pins the semantics of the
 * list, target and bundle resolution (plan decision 4, docs/01-spec.md
 * "Auth") that the pytest suite only touches in passing:
 *
 * - current_list: the X-Wocheneinkauf-List header is normalized, hashed and
 *   looked up. A missing, malformed or unknown code answers 404 list_not_found
 *   and fills the not_found bucket of the client. A known list is touched
 *   (last_access_at) when its last access is older than an hour.
 * - writable_list: current_list plus one hit in the writes bucket of the list.
 * - target_list: the X-Wocheneinkauf-Target-List header, resolved as
 *   current_list (404 transfer_target_not_found) after the source list, then
 *   as writable_list.
 * - bundle: the X-Wocheneinkauf-Bundle header names a stored bundle. Bundle
 *   reads never touch last_access_at.
 *
 * Ports: test_bundle_does_not_touch_last_access (test_bundles.py:151) and the
 * first half of test_both_codes_required_and_same_list_rejected
 * (test_transfers.py:101).
 *
 * Expected state: red, because the routes do not exist yet.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class AuthConformanceTestHelpers
{
    public const UNKNOWN = '0000-0000-0000-0000-0000-00';
    public const UNKNOWN_2 = '7777-7777-7777-7777-7777-77';

    /** Freezes the app clock at an epoch second. */
    public static function mockTimeAt(int $timestamp): void
    {
        ApiTestCase::mockTime(new DatePoint(sprintf('@%d', $timestamp)));
    }

    /** Seconds of the (mocked) clock the app uses. */
    public static function now(): int
    {
        return Clock::get()->now()->getTimestamp();
    }

    /** An integer as DBAL or JSON delivers it. */
    public static function toInt(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && \ctype_digit($value)) {
            return (int) $value;
        }

        Assert::fail(sprintf('Expected an integer, got %s', get_debug_type($value)));
    }

    public static function lastAccessAt(string $name): int
    {
        return self::toInt(ApiTestCase::secondConnection()->fetchOne('SELECT last_access_at FROM lists WHERE name = ?', [$name]));
    }

    public static function setLastAccessAt(string $name, int $timestamp): void
    {
        ApiTestCase::secondConnection()->executeStatement('UPDATE lists SET last_access_at = ? WHERE name = ?', [$timestamp, $name]);
    }

    public static function revision(string $name): int
    {
        return self::toInt(ApiTestCase::secondConnection()->fetchOne('SELECT revision FROM lists WHERE name = ?', [$name]));
    }

    /** Rows in the rate_buckets table: one per bucket key in use. */
    public static function bucketRows(): int
    {
        return self::toInt(ApiTestCase::secondConnection()->fetchOne('SELECT COUNT(*) FROM rate_buckets'));
    }

    /**
     * The distinct last_access_at values of all lists.
     *
     * @return list<int>
     */
    public static function lastAccessTimes(): array
    {
        $times = [];
        foreach (ApiTestCase::secondConnection()->fetchFirstColumn('SELECT DISTINCT last_access_at FROM lists') as $value) {
            $times[] = self::toInt($value);
        }

        return $times;
    }

    /**
     * Adds a text item and returns its JSON.
     *
     * @return array<mixed, mixed>
     */
    public static function item(string $code, string $text = 'Milch'): array
    {
        $created = ApiTestCase::addItem($text, $code)['created'] ?? null;
        if (!\is_array($created)) {
            Assert::fail('Expected created to be a list');
        }

        $item = $created[0] ?? null;
        if (!\is_array($item)) {
            Assert::fail('Expected created[0] to be an item');
        }

        return $item;
    }

    /** @param array<mixed, mixed> $item */
    public static function itemId(array $item): int
    {
        $id = $item['id'] ?? null;
        if (!\is_int($id)) {
            Assert::fail('Expected the item to carry an id');
        }

        return $id;
    }

    /** @return list<string> */
    public static function texts(string $code): array
    {
        $list = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($list, 200);
        $items = $list->json['items'] ?? null;
        if (!\is_array($items)) {
            Assert::fail('Expected the list to carry items');
        }

        $texts = [];
        foreach ($items as $item) {
            $text = \is_array($item) ? ($item['text'] ?? null) : null;
            if (!\is_string($text)) {
                Assert::fail('Expected an item with a text');
            }
            $texts[] = $text;
        }

        return $texts;
    }

    /**
     * @param array<mixed, mixed> $item
     * @param array<string, mixed> $payload
     */
    public static function transferOf(string $source, string $target, array $item, array $payload = []): ApiResponse
    {
        return self::transfer($source, $target, self::itemId($item), ['expected' => $item] + $payload);
    }

    /** @param array<string, mixed> $payload */
    public static function transfer(string $source, string $target, int $itemId, array $payload = []): ApiResponse
    {
        $payload += ['operation_id' => bin2hex(random_bytes(16))];

        return ApiTestCase::request('POST', '/items/'.$itemId.'/transfer', [
            'json' => $payload,
            'headers' => ApiTestCase::h($source) + ApiTestCase::target($target),
        ]);
    }
}

describe('current_list', function (): void {
    it('current_list — a missing, malformed or unknown code answers 404 list_not_found on every list route', function (): void {
        $code = ApiTestCase::createList();
        $routes = [
            ['GET', '/list', []],
            ['POST', '/items', ['json' => ['text' => 'Milch']]],
            ['GET', '/events', ['query' => ['since' => 0]]],
            ['PATCH', '/list', ['json' => ['name' => 'x']]],
        ];
        $codes = [null, 'nope', AuthConformanceTestHelpers::UNKNOWN];
        foreach ($codes as $unknown) {
            foreach ($routes as [$method, $uri, $options]) {
                $response = ApiTestCase::request($method, $uri, $unknown === null ? $options : $options + ['headers' => ApiTestCase::h($unknown)]);
                ApiTestCase::assertStatusCode($response, 404);
                ApiTestCase::assertDetail($response, 'list_not_found');
            }
        }

        // the known code works on the same routes
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);
    });

    it('current_list — a miss stores a not_found bucket row, a known list stores nothing', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '1']);
        $code = ApiTestCase::createList();
        $before = AuthConformanceTestHelpers::bucketRows();

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/events', ['query' => ['since' => 0], 'headers' => ApiTestCase::h($code)]), 200);
        expect(AuthConformanceTestHelpers::bucketRows())->toBe($before);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h(AuthConformanceTestHelpers::UNKNOWN)]), 404);
        expect(AuthConformanceTestHelpers::bucketRows())->toBe($before + 1);
    });

    it('not_found — the bucket belongs to the client, not to the code', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '2']);
        ApiTestCase::createList();
        foreach ([AuthConformanceTestHelpers::UNKNOWN, 'nope'] as $code) {
            ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 404);
        }
        $third = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h(AuthConformanceTestHelpers::UNKNOWN_2)]);
        ApiTestCase::assertStatusCode($third, 429);
        ApiTestCase::assertDetail($third, 'rate_limited');
    });

    it('extra: a header that reaches the server as one joined value is rejected, as in the source (app/main.py current_list)', function (): void {
        // Starlette's Headers.get() returns the first LINE. Lines that a client or a proxy
        // joined with ", " are one value there too, and "code, bogus" is not a code. The
        // SAPIs deliver repeated lines the same way, so the port never sees them apart.
        $code = ApiTestCase::createList();
        $unknown = AuthConformanceTestHelpers::UNKNOWN;

        $list = ApiTestCase::request('GET', '/list', ['headers' => ['X-Wocheneinkauf-List' => $code.', '.$unknown]]);
        ApiTestCase::assertStatusCode($list, 404);
        ApiTestCase::assertDetail($list, 'list_not_found');

        $created = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$code, ApiTestCase::createList('B')]]]);
        ApiTestCase::assertStatusCode($created, 201);
        $token = $created->json['token'] ?? null;
        ApiTestCase::assertIsString($token);

        $bundle = ApiTestCase::request('GET', '/bundle', ['headers' => ['X-Wocheneinkauf-Bundle' => $token.', bogus']]);
        ApiTestCase::assertStatusCode($bundle, 404);
        ApiTestCase::assertDetail($bundle, 'bundle_not_found');
    });
});

describe('last_access_at', function (): void {
    it('last_access_at — a list is touched when its last access is older than an hour, and only then', function (): void {
        AuthConformanceTestHelpers::mockTimeAt(1_800_000_000);
        $code = ApiTestCase::createList();
        $created = AuthConformanceTestHelpers::now();
        $revision = AuthConformanceTestHelpers::revision('Familie');
        expect(AuthConformanceTestHelpers::lastAccessAt('Familie'))->toBe($created);

        // ten seconds later: not old enough
        AuthConformanceTestHelpers::mockTimeAt($created + 10);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);
        expect(AuthConformanceTestHelpers::lastAccessAt('Familie'))->toBe($created);

        // exactly one hour: not older than the interval, so not touched
        AuthConformanceTestHelpers::mockTimeAt($created + 7200);
        AuthConformanceTestHelpers::setLastAccessAt('Familie', $created + 7200 - 3600);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);
        expect(AuthConformanceTestHelpers::lastAccessAt('Familie'))->toBe($created + 7200 - 3600);

        // one second over the hour: touched to now, the revision stays
        AuthConformanceTestHelpers::setLastAccessAt('Familie', $created + 7200 - 3601);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 200);
        expect(AuthConformanceTestHelpers::lastAccessAt('Familie'))->toBe($created + 7200)
            ->and(AuthConformanceTestHelpers::revision('Familie'))->toBe($revision);
    });

    it('last_access_at — a write touches the list like a read', function (): void {
        AuthConformanceTestHelpers::mockTimeAt(1_800_000_000);
        $code = ApiTestCase::createList();
        $now = AuthConformanceTestHelpers::now();
        AuthConformanceTestHelpers::setLastAccessAt('Familie', $now - 7200);

        ApiTestCase::addItem('Milch', $code);

        expect(AuthConformanceTestHelpers::lastAccessAt('Familie'))->toBe($now);
    });
});

describe('bundle', function (): void {
    it('test_bundle_does_not_touch_last_access — reading a bundle leaves last_access_at alone', function (): void {
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        $created = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]);
        ApiTestCase::assertStatusCode($created, 201);
        $token = $created->json['token'] ?? null;
        ApiTestCase::assertIsString($token);

        ApiTestCase::secondConnection()->executeStatement('UPDATE lists SET last_access_at = 1');

        $bundle = ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]);
        ApiTestCase::assertStatusCode($bundle, 200);

        expect(AuthConformanceTestHelpers::lastAccessTimes())->toBe([1]);
    });

    it('bundle — creating a bundle with an unknown code touches no list', function (): void {
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        ApiTestCase::secondConnection()->executeStatement('UPDATE lists SET last_access_at = 1');

        $refused = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, AuthConformanceTestHelpers::UNKNOWN, $b]]]);
        ApiTestCase::assertStatusCode($refused, 404);
        ApiTestCase::assertDetail($refused, 'list_not_found');

        expect(AuthConformanceTestHelpers::lastAccessTimes())->toBe([1]);
    });

    it('bundle — bundle reads never hit the writes bucket', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_WRITES_PER_MINUTE' => '1']);
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        $created = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]);
        ApiTestCase::assertStatusCode($created, 201);
        $token = $created->json['token'] ?? null;
        ApiTestCase::assertIsString($token);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]), 200);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]), 200);

        // the writes bucket of list A is still full
        ApiTestCase::addItem('Milch', $a);
    });
});

describe('target_list', function (): void {
    it('target_list — the source list is resolved before the target list', function (): void {
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = AuthConformanceTestHelpers::item($source);

        // both unknown: the source decides
        $both = AuthConformanceTestHelpers::transferOf('invalid', 'invalid', $item);
        ApiTestCase::assertStatusCode($both, 404);
        ApiTestCase::assertDetail($both, 'list_not_found');

        // an unknown target has its own detail
        $unknownTarget = AuthConformanceTestHelpers::transferOf($source, AuthConformanceTestHelpers::UNKNOWN, $item);
        ApiTestCase::assertStatusCode($unknownTarget, 404);
        ApiTestCase::assertDetail($unknownTarget, 'transfer_target_not_found');

        // the target may not be the source
        $same = AuthConformanceTestHelpers::transferOf($source, $source, $item);
        ApiTestCase::assertStatusCode($same, 400);
        ApiTestCase::assertDetail($same, 'transfer_same_list');

        expect(AuthConformanceTestHelpers::texts($source))->toBe(['Milch'])
            ->and(AuthConformanceTestHelpers::texts($target))->toBe([]);
    });

    it('target_list — an unknown target fills the not_found bucket of the client', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '1']);
        $source = ApiTestCase::createList('Food');
        $item = AuthConformanceTestHelpers::item($source);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('nope')]), 404);

        $limited = AuthConformanceTestHelpers::transferOf($source, AuthConformanceTestHelpers::UNKNOWN, $item);
        ApiTestCase::assertStatusCode($limited, 429);
        ApiTestCase::assertDetail($limited, 'rate_limited');
    });

    it('target_list — the writes bucket is hit once per list, source and target', function (): void {
        // The items are written under the default limit: with one write per minute every
        // further write on a list answers 429, which is what the transfers below assert.
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $other = ApiTestCase::createList('Other');
        $first = AuthConformanceTestHelpers::item($source, 'Milch');
        $second = AuthConformanceTestHelpers::item($source, 'Brot');
        $third = AuthConformanceTestHelpers::item($other, 'Hemd');

        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_WRITES_PER_MINUTE' => '1']);

        ApiTestCase::assertStatusCode(AuthConformanceTestHelpers::transferOf($source, $target, $first), 200);

        // the target's bucket is spent
        $viaTarget = AuthConformanceTestHelpers::transferOf($other, $target, $third);
        ApiTestCase::assertStatusCode($viaTarget, 429);
        ApiTestCase::assertDetail($viaTarget, 'rate_limited');

        // and so is the source's
        $viaSource = AuthConformanceTestHelpers::transferOf($source, $other, $second);
        ApiTestCase::assertStatusCode($viaSource, 429);
        ApiTestCase::assertDetail($viaSource, 'rate_limited');
    });
});

describe('order of checks', function (): void {
    it('order — the name check runs before the create buckets are consumed', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_CREATE_PER_HOUR' => '1']);
        ApiTestCase::createList('Familie');

        $invalid = ApiTestCase::request('POST', '/lists', ['json' => ['name' => '']]);
        ApiTestCase::assertStatusCode($invalid, 400);
        ApiTestCase::assertDetail($invalid, 'name must be 1-60 characters');

        $limited = ApiTestCase::request('POST', '/lists', ['json' => ['name' => 'x']]);
        ApiTestCase::assertStatusCode($limited, 429);
        ApiTestCase::assertDetail($limited, 'rate_limited');
    });

    it('order — the bundle size check runs before the bundles bucket is consumed', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_BUNDLES_PER_HOUR' => '1']);
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');

        $small = ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a]]]);
        ApiTestCase::assertStatusCode($small, 422);
        ApiTestCase::assertDetail($small, 'bundle_size');

        // the Python handler drops duplicates before the size check: two distinct codes
        ApiTestCase::assertStatusCode(ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => [$a, $b]]]), 201);
    });

    it('order — the photos bucket is hit before the caption is checked', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_PHOTOS_PER_HOUR' => '1']);
        $code = ApiTestCase::createList();
        ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code);

        $noCaption = ApiTestCase::request('POST', '/photos', ['query' => ['persist' => 'true'], 'headers' => ApiTestCase::h($code), 'raw' => ApiTestCase::JPEG]);
        ApiTestCase::assertStatusCode($noCaption, 429);
        ApiTestCase::assertDetail($noCaption, 'rate_limited');
    });

    it('order — the writes bucket is hit before the text is checked', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_WRITES_PER_MINUTE' => '1']);
        $code = ApiTestCase::createList();
        ApiTestCase::addItem('Milch', $code);

        $empty = ApiTestCase::request('POST', '/items', ['json' => ['text' => '  '], 'headers' => ApiTestCase::h($code)]);
        ApiTestCase::assertStatusCode($empty, 429);
        ApiTestCase::assertDetail($empty, 'rate_limited');
    });
});
