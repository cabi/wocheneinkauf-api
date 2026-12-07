<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;

/*
 * Ports of the list routes of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_create_list (test_api.py:127)
 * - test_create_list_bad_name (test_api.py:138)
 * - test_code_accepted_in_any_form (test_api.py:143)
 * - test_list_not_found (test_api.py:157)
 * - test_rename_bumps_revision (test_api.py:165)
 * - test_access_is_recorded (test_api.py:175)
 * - test_list_isolation (test_api.py:309)
 *
 * The tests call `codes.normalize` and `codes.generate` from app/codes.py.
 * App\Codes is not built yet, so ListsTestHelpers::normalizeCode() ports
 * `codes.normalize`, and the unknown list of test_list_not_found gets a fixed
 * code in valid form (no list exists in that test). The other helpers turn
 * values of a decoded JSON body into typed values and fail as assertions, not
 * as PHP errors, when a route is missing or answers with another body.
 */

final class ListsTestHelpers
{
    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    /** Canonical form of a code in any spelling (app/codes.py: normalize), or null if the code is invalid. */
    public static function normalizeCode(string $raw): ?string
    {
        $norm = str_replace(['o', 'i', 'l'], ['0', '1', '1'], strtolower(preg_replace('/[\s-]+/', '', $raw) ?? ''));
        if (\strlen($norm) !== 26 || preg_match('/[^'.self::ALPHABET.']/', $norm) === 1) {
            return null;
        }

        return $norm;
    }

    /**
     * The decoded JSON object of a response body.
     *
     * A missing route answers with an empty or non-JSON body. The assertion
     * turns that into a failed test instead of an "undefined array key" error.
     *
     * @return array<string, mixed>
     */
    public static function body(ApiResponse $response): array
    {
        if ($response->json === []) {
            Assert::fail(sprintf('Expected a JSON object body, got HTTP %d: %s', $response->status, $response->raw));
        }

        return $response->json;
    }

    public static function strVal(mixed $value): string
    {
        if (!\is_string($value)) {
            Assert::fail('Expected a string, got '.get_debug_type($value));
        }

        return $value;
    }

    public static function intVal(mixed $value): int
    {
        if (!\is_int($value)) {
            Assert::fail('Expected an int, got '.get_debug_type($value));
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function item(mixed $item): array
    {
        if (!\is_array($item)) {
            Assert::fail('Expected an item object, got '.get_debug_type($item));
        }

        return $item;
    }

    /**
     * @return array<int, array<array-key, mixed>>
     */
    public static function items(mixed $items): array
    {
        if (!\is_array($items)) {
            Assert::fail('Expected a list of items, got '.get_debug_type($items));
        }

        return array_map(self::item(...), array_values($items));
    }

    /**
     * The given keys of every item, in the given order (a Python list of tuples).
     *
     * @param array<int, array<array-key, mixed>> $items
     * @param array<int, string>               $keys
     *
     * @return array<int, array<int, mixed>>
     */
    public static function project(array $items, array $keys): array
    {
        return array_map(
            static fn (array $item): array => array_map(static fn (string $key): mixed => $item[$key], $keys),
            $items,
        );
    }
}

describe('test_api.py', function (): void {
    it('test_create_list — POST /lists trims the name and GET /list shows the empty list', function (): void {
        $response = ApiTestCase::request('POST', '/lists', ['json' => ['name' => '  Familie   Müller ']]);
        expect($response->status)->toBe(201);
        $body = ListsTestHelpers::body($response);
        expect($body['code'])->toMatch(ApiTestCase::CODE_RE)
            ->and($body['name'])->toBe('Familie Müller');
        $response = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h(ListsTestHelpers::strVal($body['code']))]);
        expect($response->json)->toBe(['name' => 'Familie Müller', 'items' => [], 'photos' => [], 'revision' => 0]);
    });

    it('test_create_list_bad_name — POST /lists rejects an empty or too long name', function (string $name): void {
        $response = ApiTestCase::request('POST', '/lists', ['json' => ['name' => $name]]);
        expect($response->status)->toBe(400);
    })->with([
        'empty name' => [''],
        'blank name' => ['   '],
        '61 characters' => [str_repeat('x', 61)],
    ]);

    it('test_code_accepted_in_any_form — GET /list accepts upper case, normalized, spaced and o-for-0 codes', function (): void {
        $code = ApiTestCase::createList();
        $norm = ListsTestHelpers::normalizeCode($code);
        if ($norm === null) {
            Assert::fail('codes.normalize returned null for a generated code');
        }

        foreach ([
            strtoupper($code),
            $norm,
            implode(' ', explode('-', $code)),
            str_replace('0', 'o', $norm),
        ] as $form) {
            $response = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($form)]);
            expect($response->status)->toBe(200, $form);
        }
    });

    it('test_list_not_found — an unknown or invalid list code answers 404 list_not_found', function (?string $header): void {
        $headers = $header === null ? [] : ['X-Wocheneinkauf-List' => $header];
        $response = ApiTestCase::request('GET', '/list', ['headers' => $headers]);
        expect($response->status)->toBe(404)
            ->and($response->json)->toBe(['detail' => 'list_not_found']);
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Milch'], 'headers' => $headers]);
        expect($response->json)->toBe(['detail' => 'list_not_found']);
    })->with([
        'no header' => [null],
        'empty header' => [''],
        'not a code' => ['not-a-code'],
        'valid form, unknown list' => ['zzzz-zzzz-zzzz-zzzz-zzzz-zz'],
    ]);

    it('test_rename_bumps_revision — PATCH /list trims the new name and bumps the revision', function (): void {
        $code = ApiTestCase::createList();
        $response = ApiTestCase::request('PATCH', '/list', ['json' => ['name' => ' Urlaub '], 'headers' => ApiTestCase::h($code)]);
        expect($response->json)->toBe(['name' => 'Urlaub', 'revision' => 1]);
        $body = ListsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));
        expect($body['name'])->toBe('Urlaub')
            ->and($body['revision'])->toBe(1);
        $response = ApiTestCase::request('PATCH', '/list', ['json' => ['name' => ''], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
    });

    it('test_access_is_recorded — GET /list stores the access time of a list not touched for an hour', function (): void {
        $clock = ApiTestCase::mockTime('2026-01-15 12:00:00');
        $code = ApiTestCase::createList();
        // Python sets last_access_at to 0 directly in the database, so the list counts as never accessed.
        ApiTestCase::secondConnection()->executeStatement('UPDATE lists SET last_access_at = 0');
        ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        $last = ListsTestHelpers::intVal(ApiTestCase::secondConnection()->fetchOne('SELECT last_access_at FROM lists'));
        expect(abs($last - $clock->now()->getTimestamp()))->toBeLessThan(10);
    });

    it('test_list_isolation — items and photos of one list are invisible and untouchable from another', function (): void {
        $a = ApiTestCase::createList('A');
        $b = ApiTestCase::createList('B');
        $item = ListsTestHelpers::items(ApiTestCase::addItem('Milch', $a)['created'] ?? null)[0];
        $photo = ListsTestHelpers::item(ListsTestHelpers::items(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $a, [], null)['created'] ?? null)[0]['photo']);
        $itemId = ListsTestHelpers::intVal($item['id']);
        $photoName = ListsTestHelpers::strVal($photo['name']);

        $response = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($b)]);
        expect($response->json['items'] ?? null)->toBe([]);

        foreach ([
            ['PATCH', "/items/$itemId", ['json' => ['done' => true]]],
            ['DELETE', "/items/$itemId", []],
            ['GET', "/images/$photoName", []],
        ] as [$method, $path, $options]) {
            $response = ApiTestCase::request($method, $path, ['headers' => ApiTestCase::h($b)] + $options);
            expect($response->status)->toBe(404, "$method $path");
        }

        // B clearing its done items does not touch A.
        ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($a)]);
        $response = ApiTestCase::request('DELETE', '/items', ['query' => ['done' => 'true'], 'headers' => ApiTestCase::h($b)]);
        expect(ListsTestHelpers::body($response)['removed'])->toBe(0);

        $body = ListsTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($a)]));
        expect(ListsTestHelpers::items($body['items'] ?? null))->toHaveCount(2);

        // The same text is fine in another list.
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Milch'], 'headers' => ApiTestCase::h($b)]);
        expect(ListsTestHelpers::items(ListsTestHelpers::body($response)['created'] ?? null))->toHaveCount(1);
    });
});
