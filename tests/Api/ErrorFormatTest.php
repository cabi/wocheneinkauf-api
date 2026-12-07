<?php

declare(strict_types=1);

use App\Http\ApiErrorListener;
use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/*
 * Wire-format conformance of the error catalogue (docs/01-spec.md, section
 * "Errors"). This file has no Python twin: the pytest suite asserts the
 * details one by one inside its feature tests, here every detail of the
 * catalogue is sent once and the body is checked to be exactly
 * `{"detail": "<key>"}` with the documented status.
 *
 * Catalogue: 400 empty text, text required to remember a photo, persist only
 * applies to photo items, nothing to change, cannot move an item after itself,
 * only done=true is supported, name must be 1-60 characters, label must be
 * 1-200 characters, size must be full or thumb, text too long (max 200
 * characters), note too long (max 1000 characters), transfer_same_list.
 * 404 list_not_found, bundle_not_found, item not found, photo not found,
 * image not found, privacy notice disabled, transfer_target_not_found,
 * transfer_not_found. 409 item already exists, thumbnail exists, item_changed,
 * photo_limit, transfer_changed, transfer_duplicate, transfer_expired.
 * 413 image too large. 415 JPEG expected. 422 bundle_size and framework
 * validation (string detail "<loc>: <msg>", plan open question 2).
 * 429 rate_limited with Retry-After. 500 Internal Server Error fallback.
 *
 * Not reachable over HTTP here: 500 could not create list / could not create
 * bundle (three key collisions in a row), 503 schema_outdated and the 503
 * page of a missing web build.
 *
 * Expected state: red, because the routes do not exist yet.
 */

#[SuppressWarnings(TooManyPublicMethods::class)]
final class ErrorFormatTestHelpers
{
    /** Asserts the status and that the body is exactly `{"detail": "<key>"}`. */
    public static function assertError(ApiResponse $response, int $status, string $detail): void
    {
        ApiTestCase::assertStatusCode($response, $status);
        Assert::assertSame(['detail' => $detail], json_decode($response->raw, true, flags: \JSON_THROW_ON_ERROR));
        Assert::assertStringContainsString('application/json', self::header($response, 'content-type') ?? '');
    }

    public static function header(ApiResponse $response, string $name): ?string
    {
        foreach ($response->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The n-th created item of an add or upload response.
     *
     * @param array<mixed, mixed> $body
     *
     * @return array<mixed, mixed>
     */
    public static function created(array $body, int $index): array
    {
        $created = $body['created'] ?? null;
        if (!\is_array($created)) {
            Assert::fail(sprintf('Expected created to be a list, got %s', get_debug_type($created)));
        }

        $item = $created[$index] ?? null;
        if (!\is_array($item)) {
            Assert::fail(sprintf('Expected created[%d] to be an item, got %s', $index, get_debug_type($item)));
        }

        return $item;
    }

    /**
     * Adds a text item and returns its JSON.
     *
     * @return array<mixed, mixed>
     */
    public static function item(string $code, string $text = 'Milch'): array
    {
        return self::created(ApiTestCase::addItem($text, $code), 0);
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

    /**
     * The revision of an item as the client last saw it.
     *
     * @param array<mixed, mixed> $item
     */
    public static function itemRev(array $item): int
    {
        $rev = $item['rev'] ?? null;
        if (!\is_int($rev)) {
            Assert::fail('Expected the item to carry a rev');
        }

        return $rev;
    }

    /**
     * `item["photo"]["id"]`.
     *
     * @param array<mixed, mixed> $item
     */
    public static function photoId(array $item): int
    {
        $photo = $item['photo'] ?? null;
        if (!\is_array($photo)) {
            Assert::fail('Expected the item to carry a photo');
        }

        $id = $photo['id'] ?? null;
        ApiTestCase::assertIsInt($id);

        return $id;
    }
    /** A random operation id, as the clients generate it (uuid4 hex). */
    public static function operationId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Transfer body: operation id plus the item the client last saw.
     *
     * @param array<mixed, mixed> $item
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public static function transferBody(array $item, array $extra = []): array
    {
        return ['operation_id' => self::operationId(), 'expected' => $item] + $extra;
    }

    /** @param array<string, mixed> $payload */
    public static function transfer(string $source, string $target, int $itemId, array $payload): ApiResponse
    {
        return ApiTestCase::request('POST', '/items/'.$itemId.'/transfer', [
            'json' => $payload,
            'headers' => ApiTestCase::h($source) + ApiTestCase::target($target),
        ]);
    }
    /**
     * Transfers an item the client last saw in the given state.
     *
     * @param array<mixed, mixed> $item
     */
    public static function transferOf(string $source, string $target, array $item): ApiResponse
    {
        return self::transfer($source, $target, self::itemId($item), self::transferBody($item));
    }

    /** @param array<mixed, mixed> $item */
    public static function undoOf(string $source, string $target, array $item, string $operationId): ApiResponse
    {
        return self::undo($source, $target, self::itemId($item), $operationId);
    }

    public static function undo(string $source, string $target, int $itemId, string $operationId): ApiResponse
    {
        return ApiTestCase::request('POST', '/items/'.$itemId.'/transfer/undo', [
            'json' => ['operation_id' => $operationId],
            'headers' => ApiTestCase::h($source) + ApiTestCase::target($target),
        ]);
    }

}

describe('error catalogue', function (): void {
    it('error catalogue — empty text is 400 with exactly {"detail": "empty text"}', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('POST', '/items', ['json' => ['text' => '   '], 'headers' => ApiTestCase::h($code)]),
            400,
            'empty text',
        );
    });

    it('error catalogue — text required to remember a photo is 400', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('POST', '/photos', [
                'query' => ['persist' => 'true'],
                'headers' => ApiTestCase::h($code),
                'raw' => ApiTestCase::JPEG,
            ]),
            400,
            'text required to remember a photo',
        );
    });

    it('error catalogue — persist only applies to photo items is 400', function (): void {
        $code = ApiTestCase::createList();
        $text = ErrorFormatTestHelpers::item($code);
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($text), ['json' => ['persist' => true], 'headers' => ApiTestCase::h($code)]),
            400,
            'persist only applies to photo items',
        );
    });

    it('error catalogue — nothing to change is 400 for a PATCH without fields', function (): void {
        $code = ApiTestCase::createList();
        $item = ErrorFormatTestHelpers::item($code);
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($item), ['raw' => '{}', 'headers' => ['Content-Type' => 'application/json'] + ApiTestCase::h($code)]),
            400,
            'nothing to change',
        );
    });

    it('error catalogue — cannot move an item after itself is 400', function (): void {
        $code = ApiTestCase::createList();
        $item = ErrorFormatTestHelpers::item($code);
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('POST', '/items/'.ErrorFormatTestHelpers::itemId($item).'/move', ['json' => ['after' => ErrorFormatTestHelpers::itemId($item)], 'headers' => ApiTestCase::h($code)]),
            400,
            'cannot move an item after itself',
        );
    });

    it('error catalogue — only done=true is supported is 400 for a bare DELETE /items', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::item($code);
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('DELETE', '/items', ['headers' => ApiTestCase::h($code)]),
            400,
            'only done=true is supported',
        );
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('DELETE', '/items', ['query' => ['done' => 'false'], 'headers' => ApiTestCase::h($code)]),
            400,
            'only done=true is supported',
        );
    });

    it('error catalogue — name must be 1-60 characters is 400 for empty and long names', function (): void {
        foreach (['', str_repeat('x', 61)] as $name) {
            ErrorFormatTestHelpers::assertError(
                ApiTestCase::request('POST', '/lists', ['json' => ['name' => $name]]),
                400,
                'name must be 1-60 characters',
            );
        }
    });

    it('error catalogue — label must be 1-200 characters is 400 for empty and long labels', function (): void {
        $code = ApiTestCase::createList();
        $photoId = ErrorFormatTestHelpers::photoId(ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        foreach (['', '   ', str_repeat('x', 201)] as $label) {
            ErrorFormatTestHelpers::assertError(
                ApiTestCase::request('PATCH', '/photos/'.$photoId, ['json' => ['label' => $label], 'headers' => ApiTestCase::h($code)]),
                400,
                'label must be 1-200 characters',
            );
        }
    });

    it('error catalogue — size must be full or thumb is 400 for other sizes', function (): void {
        $code = ApiTestCase::createList();
        $photoId = ErrorFormatTestHelpers::photoId(ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        $photo = ApiTestCase::secondConnection()->fetchOne('SELECT name FROM photos WHERE id = ?', [$photoId]);
        ApiTestCase::assertIsString($photo);
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('GET', '/images/'.$photo, ['query' => ['size' => 'large'], 'headers' => ApiTestCase::h($code)]),
            400,
            'size must be full or thumb',
        );
    });

    it('error catalogue — text too long (max 200 characters) is 400', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('POST', '/items', ['json' => ['text' => str_repeat('x', 201)], 'headers' => ApiTestCase::h($code)]),
            400,
            'text too long (max 200 characters)',
        );
    });

    it('error catalogue — note too long (max 1000 characters) is 400', function (): void {
        $code = ApiTestCase::createList();
        $item = ErrorFormatTestHelpers::item($code);
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($item), ['json' => ['note' => str_repeat('x', 1001)], 'headers' => ApiTestCase::h($code)]),
            400,
            'note too long (max 1000 characters)',
        );
    });

    it('error catalogue — transfer_same_list is 400 when source and target are the same list', function (): void {
        $code = ApiTestCase::createList();
        $item = ErrorFormatTestHelpers::item($code);
        ErrorFormatTestHelpers::assertError(
            ErrorFormatTestHelpers::transferOf($code, $code, $item),
            400,
            'transfer_same_list',
        );
    });

    it('error catalogue — list_not_found is 404 for a missing, malformed and unknown code', function (): void {
        ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(ApiTestCase::request('GET', '/list'), 404, 'list_not_found');
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('nope')]),
            404,
            'list_not_found',
        );
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00')]),
            404,
            'list_not_found',
        );
    });

    it('error catalogue — bundle_not_found is 404 for an unknown bundle token', function (): void {
        ApiTestCase::createList();
        foreach (['nope', '00000000000000000000000000000000'] as $token) {
            ErrorFormatTestHelpers::assertError(
                ApiTestCase::request('GET', '/bundle', ['headers' => ApiTestCase::bundle($token)]),
                404,
                'bundle_not_found',
            );
        }
    });

    it('error catalogue — item not found is 404 for an unknown item id', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/99999', ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]),
            404,
            'item not found',
        );
    });

    it('error catalogue — photo not found is 404 for an unknown photo id', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/photos/99999', ['json' => ['label' => 'x'], 'headers' => ApiTestCase::h($code)]),
            404,
            'photo not found',
        );
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PUT', '/photos/99999/thumb', ['headers' => ApiTestCase::h($code), 'raw' => "\xff\xd8\xff\xdb"]),
            404,
            'photo not found',
        );
    });

    it('error catalogue — image not found is 404 for an unknown image name', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('GET', '/images/'.str_repeat('c', 32).'.jpg', ['headers' => ApiTestCase::h($code)]),
            404,
            'image not found',
        );
    });

    it('error catalogue — privacy notice disabled is 404 when the privacy notice is off', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_PRIVACY' => 'off']);
        ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(ApiTestCase::request('GET', '/privacy'), 404, 'privacy notice disabled');
    });

    it('error catalogue — transfer_target_not_found is 404 for an unknown target list', function (): void {
        $source = ApiTestCase::createList('Food');
        ApiTestCase::createList('Clothes');
        $item = ErrorFormatTestHelpers::item($source);
        ErrorFormatTestHelpers::assertError(
            ErrorFormatTestHelpers::transferOf($source, '0000-0000-0000-0000-0000-00', $item),
            404,
            'transfer_target_not_found',
        );
    });

    it('error catalogue — transfer_not_found is 404 when the undo has no receipt', function (): void {
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = ErrorFormatTestHelpers::item($source);
        ErrorFormatTestHelpers::assertError(
            ErrorFormatTestHelpers::undoOf($source, $target, $item, '00000000000000000000000000000000'),
            404,
            'transfer_not_found',
        );
    });

    it('error catalogue — item already exists is 409 when a PATCH renames an item onto an existing text', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::item($code, 'Brot');
        $milk = ErrorFormatTestHelpers::item($code, 'Milch');
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($milk), ['json' => ['text' => 'Brot'], 'headers' => ApiTestCase::h($code)]),
            409,
            'item already exists',
        );
    });

    it('error catalogue — thumbnail exists is 409 for a second thumbnail upload', function (): void {
        $code = ApiTestCase::createList();
        $photoId = ErrorFormatTestHelpers::photoId(ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        $thumb = ['headers' => ApiTestCase::h($code), 'raw' => "\xff\xd8\xff\xdb"];
        ApiTestCase::assertStatusCode(ApiTestCase::request('PUT', '/photos/'.$photoId.'/thumb', $thumb), 200);
        ErrorFormatTestHelpers::assertError(ApiTestCase::request('PUT', '/photos/'.$photoId.'/thumb', $thumb), 409, 'thumbnail exists');
    });

    it('error catalogue — item_changed is 409 for a stale base revision', function (): void {
        $code = ApiTestCase::createList();
        $item = ErrorFormatTestHelpers::item($code);
        $stale = ErrorFormatTestHelpers::itemRev($item) + 1;
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($item), [
                'query' => ['base' => (string) $stale],
                'json' => ['done' => true],
                'headers' => ApiTestCase::h($code),
            ]),
            409,
            'item_changed',
        );
    });

    it('error catalogue — photo_limit is 409 when the list already keeps the maximum of photos', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '1']);
        $code = ApiTestCase::createList();
        $photo = ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0);
        $other = ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code, ['text' => 'Käse']), 0);
        ApiTestCase::assertStatusCode(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($photo), [
                'json' => ['text' => '🍝 Lasagne', 'persist' => true],
                'headers' => ApiTestCase::h($code),
            ]),
            200,
        );
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($other), ['json' => ['persist' => true], 'headers' => ApiTestCase::h($code)]),
            409,
            'photo_limit',
        );
    });

    it('error catalogue — transfer_changed is 409 when the item changed since the client saw it', function (): void {
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = ErrorFormatTestHelpers::item($source);
        ApiTestCase::assertStatusCode(
            ApiTestCase::request('PATCH', '/items/'.ErrorFormatTestHelpers::itemId($item), ['json' => ['text' => 'Water'], 'headers' => ApiTestCase::h($source)]),
            200,
        );
        ErrorFormatTestHelpers::assertError(
            ErrorFormatTestHelpers::transferOf($source, $target, $item),
            409,
            'transfer_changed',
        );
    });

    it('error catalogue — transfer_duplicate is 409 when the target list already has that item', function (): void {
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = ErrorFormatTestHelpers::item($source);
        ErrorFormatTestHelpers::item($target, 'Shirt');
        ErrorFormatTestHelpers::assertError(
            ErrorFormatTestHelpers::transfer($source, $target, ErrorFormatTestHelpers::itemId($item), ErrorFormatTestHelpers::transferBody($item, ['text' => 'Shirt'])),
            409,
            'transfer_duplicate',
        );
    });

    it('error catalogue — transfer_expired is 409 when the receipt is older than an hour', function (): void {
        ApiTestCase::mockTime('2022-01-01 12:00:00');
        $source = ApiTestCase::createList('Food');
        $target = ApiTestCase::createList('Clothes');
        $item = ErrorFormatTestHelpers::item($source);
        $operation = ErrorFormatTestHelpers::operationId();
        $payload = ['operation_id' => $operation, 'expected' => $item];
        ApiTestCase::assertStatusCode(
            ErrorFormatTestHelpers::transfer($source, $target, ErrorFormatTestHelpers::itemId($item), $payload),
            200,
        );
        ApiTestCase::secondConnection()->executeStatement('UPDATE item_transfers SET created_at = 0');
        ErrorFormatTestHelpers::assertError(
            ErrorFormatTestHelpers::undoOf($source, $target, $item, $operation),
            409,
            'transfer_expired',
        );
    });

    it('error catalogue — image too large is 413 for an upload above the size limit', function (): void {
        $code = ApiTestCase::createList();
        $photoId = ErrorFormatTestHelpers::photoId(ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PUT', '/photos/'.$photoId.'/thumb', [
                'headers' => ApiTestCase::h($code),
                'raw' => "\xff\xd8\xff\xdb".str_repeat("\0", 200 * 1024),
            ]),
            413,
            'image too large',
        );
    });

    it('error catalogue — JPEG expected is 415 for a body that is not a JPEG', function (): void {
        $code = ApiTestCase::createList();
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('POST', '/photos', ['headers' => ApiTestCase::h($code), 'raw' => 'GIF89a']),
            415,
            'JPEG expected',
        );
        $photoId = ErrorFormatTestHelpers::photoId(ErrorFormatTestHelpers::created(ApiTestCase::uploadPhoto(ApiTestCase::JPEG, $code), 0));
        ErrorFormatTestHelpers::assertError(
            ApiTestCase::request('PUT', '/photos/'.$photoId.'/thumb', ['headers' => ApiTestCase::h($code), 'raw' => 'GIF89a']),
            415,
            'JPEG expected',
        );
    });

    it('error catalogue — bundle_size is 422 outside 2 to 20 lists', function (): void {
        $code = ApiTestCase::createList();
        // duplicates are dropped before the check: the upper bound needs distinct codes
        $alphabet = '0123456789abcdefghjkmnpqrstvwxyz';
        $many = array_map(static fn (int $i): string => str_repeat($alphabet[$i], 26), range(0, 20));
        foreach ([[$code], $many] as $codes) {
            ErrorFormatTestHelpers::assertError(
                ApiTestCase::request('POST', '/bundles', ['json' => ['codes' => $codes]]),
                422,
                'bundle_size',
            );
        }
    });

    it('error catalogue — rate_limited is 429 with a Retry-After header on every 429', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE' => '1']);
        ApiTestCase::createList();
        ApiTestCase::assertStatusCode(
            ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00')]),
            404,
        );
        $limited = ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h('0000-0000-0000-0000-0000-00')]);
        ErrorFormatTestHelpers::assertError($limited, 429, 'rate_limited');
        $retryAfter = ErrorFormatTestHelpers::header($limited, 'retry-after');
        ApiTestCase::assertIsString($retryAfter, 'Every 429 carries Retry-After');
        Assert::assertMatchesRegularExpression('/^\d+$/', $retryAfter);
        expect((int) $retryAfter)->toBeGreaterThanOrEqual(1);
    });

    it('422 validation — the detail is a string "<loc>: <msg>"', function (): void {
        $missing = ApiTestCase::request('POST', '/lists', ['raw' => '{}', 'headers' => ['Content-Type' => 'application/json']]);
        ApiTestCase::assertStatusCode($missing, 422);
        expect($missing->json)->toBe(['detail' => 'body.name: Field required'])
            ->and($missing->raw)->toBe('{"detail":"body.name: Field required"}');

        // a wrong type is reported the same way: one string, never an array. The list must
        // be valid: FastAPI resolves the list dependency (404) before it validates the body.
        $wrongType = ApiTestCase::request('POST', '/items', ['json' => ['text' => 123], 'headers' => ApiTestCase::h(ApiTestCase::createList())]);
        ApiTestCase::assertStatusCode($wrongType, 422);
        $detail = $wrongType->json['detail'] ?? null;
        ApiTestCase::assertIsString($detail);
        Assert::assertNotSame('', $detail);
        ApiTestCase::assertStatusCode(ApiTestCase::request('POST', '/lists', ['raw' => '{', 'headers' => ['Content-Type' => 'application/json']]), 422);
    });

    it('500 fallback — any other exception answers {"detail":"Internal Server Error"}', function (): void {
        expect(class_exists(ApiErrorListener::class))->toBeTrue('The class '.ApiErrorListener::class.' does not exist yet');

        $kernel = ApiTestCase::bootTestKernel();
        $dispatcher = ApiTestCase::serviceContainer()->get('event_dispatcher');
        if (!$dispatcher instanceof \Symfony\Component\EventDispatcher\EventDispatcherInterface) {
            Assert::fail('The test container has no event_dispatcher service');
        }

        $event = new ExceptionEvent($kernel, \Symfony\Component\HttpFoundation\Request::create('/list'), HttpKernelInterface::MAIN_REQUEST, new RuntimeException('boom'));
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);
        $response = $event->getResponse();

        expect($response)->not->toBeNull()
            ->and($response?->getStatusCode())->toBe(500)
            ->and($response?->getContent())->toBe('{"detail":"Internal Server Error"}');
    });
});
