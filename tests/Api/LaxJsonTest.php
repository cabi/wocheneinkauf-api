<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;

/*
 * JSON bodies follow pydantic's lax mode, which FastAPI applies to the request
 * models of app/main.py. The accepted shapes and the messages of the rejected
 * ones come from a probe of FastAPI 0.165.2 with pydantic 2.14.4; this file
 * has no pytest twin.
 *
 * A bool field (done, persist and the thumb of a snapshot photo) takes true,
 * false, 1, 0, 1.0, 0.0 and the strings true/false/1/0/on/off/yes/no/t/f/y/n in
 * any case. Any other whole number is "unable to interpret input"; a float with
 * a fraction and any other type are "not a valid boolean". Strings are compared
 * without trimming.
 *
 * An int field (photo_id, after, and id and created_at of a snapshot) takes an
 * int, true and false (as 1 and 0), a whole float inside the 64-bit range, and
 * a string that Python's int() takes (with surrounding whitespace) or a decimal
 * with a zero fraction. The port stores the converted values: "photo_id": "5"
 * is the photo with the id 5.
 */

/** @return array<string, mixed> */
function laxBody(ApiResponse $response): array
{
    if ($response->json === []) {
        Assert::fail(sprintf('Expected a JSON object body, got HTTP %d: %s', $response->status, $response->raw));
    }

    return $response->json;
}

/**
 * The items in the "created" list of the body of POST /items or POST /photos.
 *
 * @param array<mixed, mixed> $body
 * @return array<array<mixed, mixed>>
 */
function laxCreated(array $body): array
{
    $created = $body['created'] ?? null;
    ApiTestCase::assertIsArray($created);

    return array_map(static function (mixed $item): array {
        ApiTestCase::assertIsArray($item);

        return $item;
    }, $created);
}

/**
 * The first created item of the body of POST /items or POST /photos.
 *
 * @param array<mixed, mixed> $body
 * @return array<mixed, mixed>
 */
function laxItem(array $body): array
{
    $item = laxCreated($body)[0] ?? null;
    ApiTestCase::assertIsArray($item);

    return $item;
}

/** @return array<string, mixed> */
function laxGetList(string $code): array
{
    $response = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]);
    ApiTestCase::assertStatusCode($response, 200);

    return laxBody($response);
}

/** @return array<mixed> */
function laxPhotos(string $code): array
{
    $photos = laxGetList($code)['photos'] ?? null;
    ApiTestCase::assertIsArray($photos);

    return $photos;
}

/**
 * A text item, as POST /items creates it.
 *
 * @return array<mixed, mixed>
 */
function laxTextItem(string $code): array
{
    $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'Milch'], 'headers' => ApiTestCase::h($code)]);

    return laxItem(laxBody($response));
}

/** @param array<mixed, mixed> $item */
function laxItemId(array $item): int
{
    $id = $item['id'] ?? null;
    ApiTestCase::assertIsInt($id);

    return $id;
}

/** @return array<string, string> */
function laxJsonHeaders(string $code): array
{
    return ['Content-Type' => 'application/json'] + ApiTestCase::h($code);
}

/**
 * Sends the body and asserts that the app answers 422 with the detail, as the
 * string of a FastAPI 422 ("body.<field>: <message>").
 *
 * @param array<string, string> $headers
 */
function laxRejected(string $method, string $uri, string $body, string $detail, array $headers): void
{
    $response = ApiTestCase::request($method, $uri, ['raw' => $body, 'headers' => $headers]);
    ApiTestCase::assertStatusCode($response, 422);
    expect($response->json)->toBe(['detail' => $detail]);
}

/**
 * The body of a transfer that expects the snapshot.
 *
 * @param array<mixed, mixed> $snapshot
 */
function laxTransferBody(array $snapshot): string
{
    return json_encode(['operation_id' => bin2hex(random_bytes(16)), 'expected' => $snapshot], \JSON_THROW_ON_ERROR);
}

describe('lax JSON bodies', function (): void {
    it('PATCH /items/{id} takes 1, 0, 1.0, 0.0 and the bool words for done', function (): void {
        $code = ApiTestCase::createList();
        $id = laxItemId(laxTextItem($code));
        $cases = [
            ['{"done":1}', true],
            ['{"done":1.0}', true],
            ['{"done":"on"}', true],
            ['{"done":"TRUE"}', true],
            ['{"done":"Yes"}', true],
            ['{"done":"y"}', true],
            ['{"done":"t"}', true],
            ['{"done":"1"}', true],
            ['{"done":0}', false],
            ['{"done":0.0}', false],
            ['{"done":-0.0}', false],
            ['{"done":"No"}', false],
            ['{"done":"OFF"}', false],
            ['{"done":"n"}', false],
            ['{"done":"f"}', false],
            ['{"done":"0"}', false],
        ];
        foreach ($cases as [$body, $done]) {
            $response = ApiTestCase::request('PATCH', "/items/$id", ['raw' => $body, 'headers' => laxJsonHeaders($code)]);
            ApiTestCase::assertStatusCode($response, 200);
            expect(laxBody($response)['done'] ?? null)->toBe($done);
        }
    });

    it('PATCH /items/{id} takes 0 and 1 for persist of a photo item', function (): void {
        $code = ApiTestCase::createList();
        $id = laxItemId(laxItem(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Brot', 'persist' => 'true'])));

        $response = ApiTestCase::request('PATCH', "/items/$id", ['raw' => '{"persist":0}', 'headers' => laxJsonHeaders($code)]);
        ApiTestCase::assertStatusCode($response, 200);
        expect(laxPhotos($code))->toBe([]);

        $response = ApiTestCase::request('PATCH', "/items/$id", ['raw' => '{"persist":"yes"}', 'headers' => laxJsonHeaders($code)]);
        ApiTestCase::assertStatusCode($response, 200);
        expect(laxPhotos($code))->toHaveCount(1);
    });

    it('POST /items takes a string, a float and true for photo_id and stores the int', function (): void {
        $code = ApiTestCase::createList();
        $item = laxItem(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Brot', 'persist' => 'true']));
        $photo = $item['photo'] ?? null;
        ApiTestCase::assertIsArray($photo);
        $id = laxItemId($item);

        // The first photo of a test has the id 1, which is also the value of true and of every spelling of the float 1.
        $bodies = [
            sprintf('{"photo_id":"%d"}', $id),
            sprintf('{"photo_id":%d.0}', $id),
            sprintf('{"photo_id":" %d "}', $id),
            sprintf('{"photo_id":"%d.000"}', $id),
        ];
        if ($id === 1) {
            $bodies = [...$bodies, '{"photo_id":true}', '{"photo_id":1e0}', '{"photo_id":"01"}', '{"photo_id":"+1"}', "{\"photo_id\":\"1\\t\"}"];
        }
        foreach ($bodies as $body) {
            $response = ApiTestCase::request('POST', '/items', ['raw' => $body, 'headers' => laxJsonHeaders($code)]);
            ApiTestCase::assertStatusCode($response, 200);
            expect(laxItem(laxBody($response))['photo'] ?? null)->toBe($photo);
        }
    });

    it('POST /items/{id}/move takes a string for after', function (): void {
        $code = ApiTestCase::createList();
        $created = laxCreated(laxBody(ApiTestCase::request('POST', '/items', ['json' => ['text' => 'A, B, C, D'], 'headers' => ApiTestCase::h($code)])));
        [$a, , $c] = array_map(laxItemId(...), $created);

        $response = ApiTestCase::request('POST', "/items/$a/move", ['raw' => sprintf('{"after":"%d"}', $c), 'headers' => laxJsonHeaders($code)]);
        ApiTestCase::assertStatusCode($response, 200);
        $items = laxGetList($code)['items'] ?? null;
        ApiTestCase::assertIsArray($items);
        expect(array_column($items, 'text'))->toBe(['B', 'C', 'A', 'D']);
    });

    it('POST /items/{id}/transfer takes 1 for persist and lax values in the snapshot', function (): void {
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = laxItem(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $source, ['text' => 'Brot']));
        $createdAt = $item['created_at'] ?? null;
        $photo = $item['photo'] ?? null;
        ApiTestCase::assertIsInt($createdAt);
        ApiTestCase::assertIsArray($photo);
        // The snapshot as other spellings of the stored values.
        $expected = ['id' => (string) laxItemId($item), 'created_at' => (float) $createdAt, 'done' => 0, 'photo' => ['thumb' => '0'] + $photo] + $item;

        $response = ApiTestCase::request('POST', '/items/'.laxItemId($item).'/transfer', [
            'json' => ['operation_id' => bin2hex(random_bytes(16)), 'expected' => $expected, 'text' => 'Shirt', 'persist' => 1],
            'headers' => ApiTestCase::h($source) + ApiTestCase::target($target),
        ]);
        ApiTestCase::assertStatusCode($response, 200);
        expect(laxPhotos($target))->toHaveCount(1);
    });

    it('rejected bool values answer 422 with the pydantic message', function (): void {
        $code = ApiTestCase::createList();
        $id = laxItemId(laxTextItem($code));
        $headers = laxJsonHeaders($code);
        $uri = "/items/$id";
        $unable = 'Input should be a valid boolean, unable to interpret input';
        $invalid = 'Input should be a valid boolean';

        laxRejected('PATCH', $uri, '{"done":2}', "body.done: $unable", $headers);
        laxRejected('PATCH', $uri, '{"done":2.0}', "body.done: $unable", $headers);
        laxRejected('PATCH', $uri, '{"done":"maybe"}', "body.done: $unable", $headers);
        laxRejected('PATCH', $uri, '{"done":" true"}', "body.done: $unable", $headers);
        laxRejected('PATCH', $uri, '{"done":1.5}', "body.done: $invalid", $headers);
        laxRejected('PATCH', $uri, '{"done":[]}', "body.done: $invalid", $headers);
        laxRejected('PATCH', $uri, '{"done":{}}', "body.done: $invalid", $headers);
        laxRejected('PATCH', $uri, '{"done":0.5}', "body.done: $invalid", $headers);
        laxRejected('PATCH', $uri, '{"done":-1}', "body.done: $unable", $headers);
        laxRejected('PATCH', $uri, '{"done":"1.0"}', "body.done: $unable", $headers);
        laxRejected('PATCH', $uri, '{"done":"01"}', "body.done: $unable", $headers);
    });

    it('rejected int values answer 422 with the pydantic message', function (): void {
        $code = ApiTestCase::createList();
        $id = laxItemId(laxTextItem($code));
        $headers = laxJsonHeaders($code);
        $fraction = 'Input should be a valid integer, got a number with a fractional part';
        $unparsed = 'Input should be a valid integer, unable to parse string as an integer';
        $tooLarge = 'Unable to parse input string as an integer, exceeded maximum size';

        laxRejected('POST', '/items', '{"photo_id":5.5}', "body.photo_id: $fraction", $headers);
        laxRejected('POST', '/items', '{"photo_id":"abc"}', "body.photo_id: $unparsed", $headers);
        laxRejected('POST', '/items', '{"photo_id":"5.5"}', "body.photo_id: $unparsed", $headers);
        laxRejected('POST', '/items', '{"photo_id":1e30}', "body.photo_id: $tooLarge", $headers);
        laxRejected('POST', '/items', '{"photo_id":[]}', 'body.photo_id: Input should be a valid integer', $headers);
        laxRejected('POST', '/items', '{"photo_id":{}}', 'body.photo_id: Input should be a valid integer', $headers);
        laxRejected('POST', '/items', '{"photo_id":" 1.5 "}', "body.photo_id: $unparsed", $headers);
        laxRejected('POST', '/items', '{"photo_id":"1e3"}', "body.photo_id: $unparsed", $headers);
        laxRejected('POST', "/items/$id/move", '{"after":"5e2"}', "body.after: $unparsed", $headers);
    });

    it('the snapshot of a transfer follows the same rules under its own location', function (): void {
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = laxTextItem($source);
        $headers = laxJsonHeaders($source) + ApiTestCase::target($target);
        $uri = '/items/'.laxItemId($item).'/transfer';

        $snapshot = $item;
        $snapshot['id'] = 1.5;
        laxRejected('POST', $uri, laxTransferBody($snapshot), 'body.expected.id: Input should be a valid integer, got a number with a fractional part', $headers);

        $snapshot = $item;
        $snapshot['done'] = 2;
        laxRejected('POST', $uri, laxTransferBody($snapshot), 'body.expected.done: Input should be a valid boolean, unable to interpret input', $headers);

        $snapshot = $item;
        unset($snapshot['text']);
        laxRejected('POST', $uri, laxTransferBody($snapshot), 'body.expected.text: Field required', $headers);
    });
});
