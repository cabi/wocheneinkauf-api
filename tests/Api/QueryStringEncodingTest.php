<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

/*
 * PHP only, no Python twin: Starlette replaces bytes of the query
 * string that are not UTF-8 with U+FFFD. PHP keeps them, and such a value
 * that reached the database failed the statement (500) or was stored as "?".
 * A string query parameter that is not UTF-8 is now a 422, before anything
 * reads or writes the list.
 */

describe('POST /photos query encoding', function (): void {
    it('extra: a string query parameter with bytes that are not UTF-8 is a 422, and nothing is stored', function (): void {
        $code = ApiTestCase::createList();

        foreach (['note' => "\xff\xfe", 'text' => "\xff", 'author' => "\xff"] as $name => $bytes) {
            $response = ApiTestCase::request('POST', '/photos', [
                'query' => [$name => $bytes],
                'raw' => ApiTestCase::JPEG,
                'headers' => ['Content-Type' => 'image/jpeg'] + ApiTestCase::h($code),
            ]);
            ApiTestCase::assertStatusCode($response, 422);
            ApiTestCase::assertDetail($response, "query.$name: Input should be a valid string");
        }

        $list = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
        expect($list->json['items'] ?? null)->toBe([]);
    });

    it('extra: string query parameters that are valid UTF-8 keep their value', function (): void {
        $code = ApiTestCase::createList();

        $body = ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Brötchen', 'author' => 'Jürgen', 'note' => '½ Pfund']);

        $created = $body['created'] ?? null;
        ApiTestCase::assertIsArray($created);
        $item = $created[0] ?? null;
        ApiTestCase::assertIsArray($item);

        expect($item)
            ->toHaveKey('text', 'Brötchen')
            ->toHaveKey('author', 'Jürgen')
            ->toHaveKey('note', '½ Pfund');
    });
});
