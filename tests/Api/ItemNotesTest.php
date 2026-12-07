<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;

/*
 * Ports of the item note tests of tests/test_notes.py
 * (wocheneinkauf-api-docker), lines 17-66 and 85:
 *
 * - test_add_with_note_and_list_shows_it (test_notes.py:17)
 * - test_note_is_plain_text_but_its_link_wins (test_notes.py:29)
 * - test_note_length (test_notes.py:42)
 * - test_bulk_gives_every_item_the_note (test_notes.py:49)
 * - test_revived_duplicate_takes_a_sent_note (test_notes.py:55)
 * - test_patch_note (test_notes.py:66)
 * - test_photo_items_have_notes (test_notes.py:85)
 *
 * The transfer rows of the file (test_notes.py:99, 115, 124) belong to the
 * transfer domain. ItemNotesTestHelpers turns values of a decoded JSON body
 * into typed values and fails as an assertion, never as a PHP error, when a
 * route is missing or answers with another body.
 */

final class ItemNotesTestHelpers
{
    /**
     * The decoded JSON object of a response body.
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
     * @param array<string, mixed> $body
     *
     * @return array<int, array<array-key, mixed>>
     */
    public static function created(array $body): array
    {
        return self::items($body['created'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    public static function firstCreated(array $body): array
    {
        $created = self::created($body);
        if (!isset($created[0])) {
            Assert::fail('Expected at least one created item');
        }

        return $created[0];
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

    /**
     * The id of the photo an item carries.
     *
     * @param array<array-key, mixed> $item
     */
    public static function photoId(array $item): int
    {
        $photo = $item['photo'] ?? null;
        if (!\is_array($photo)) {
            Assert::fail('Expected the item to carry a photo, got '.get_debug_type($photo));
        }

        return self::intVal($photo['id'] ?? null);
    }

}

describe('test_notes.py', function (): void {
    it('test_add_with_note_and_list_shows_it — a sent note is trimmed and normalized, an empty note is none', function (): void {
        $code = ApiTestCase::createList();
        $body = ApiTestCase::addItem('Milch', $code, ['note' => "  2 Liter\r\nfettarm  "]);
        expect(ItemNotesTestHelpers::firstCreated($body)['note'])->toBe("2 Liter\nfettarm");
        $body = ApiTestCase::addItem('Brot', $code);
        expect(ItemNotesTestHelpers::firstCreated($body)['note'])->toBeNull();
        $body = ApiTestCase::addItem('Käse', $code, ['note' => '   ']);
        expect(ItemNotesTestHelpers::firstCreated($body)['note'])->toBeNull();
        $body = ItemNotesTestHelpers::body(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]));
        expect(ItemNotesTestHelpers::project(ItemNotesTestHelpers::items($body['items'] ?? null), ['text', 'note']))->toBe([
            ['Milch', "2 Liter\nfettarm"], ['Brot', null], ['Käse', null],
        ]);
    });

    it('test_note_is_plain_text_but_its_link_wins — the note picks no emoji, and its first link is the item link', function (): void {
        $code = ApiTestCase::createList();
        $item = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Hemd', $code, ['note' => '🍅 https://a.de/tomaten']));
        expect($item['emoji'])->toBeNull()
            ->and($item['link'])->toBe('https://a.de/tomaten')
            ->and($item['note'])->toBe('🍅 https://a.de/tomaten');
        $item = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Hose https://text.de', $code, ['note' => 'blau https://note.de']));
        expect($item['link'])->toBe('https://note.de');
        $itemId = ItemNotesTestHelpers::intVal($item['id']);
        $response = ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['note' => 'blau'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemNotesTestHelpers::body($response)['link'])->toBe('https://text.de');
        // The duplicate check ignores notes.
        $body = ApiTestCase::addItem('HEMD', $code, ['note' => 'blau']);
        expect($body['skipped'])->toBe(1);
    });

    it('test_note_length — a note of 1000 characters is accepted, 1001 are rejected', function (): void {
        $code = ApiTestCase::createList();
        $body = ApiTestCase::addItem('A', $code, ['note' => str_repeat('x', 1000)]);
        expect(ItemNotesTestHelpers::firstCreated($body)['note'])->toBe(str_repeat('x', 1000));
        $response = ApiTestCase::request('POST', '/items', ['json' => ['text' => 'B', 'note' => str_repeat('x', 1001)], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
        expect(ItemNotesTestHelpers::body($response)['detail'])->toBeString()->toContain('note');
    });

    it('test_bulk_gives_every_item_the_note — a bulk add stores the note on every created item', function (): void {
        $code = ApiTestCase::createList();
        $body = ApiTestCase::addItem('Milch, Brot', $code, ['note' => 'Bio']);
        expect(array_column(ItemNotesTestHelpers::created($body), 'note'))->toBe(['Bio', 'Bio']);
    });

    it('test_revived_duplicate_takes_a_sent_note — re-adding a done item keeps its note unless the client sends one', function (): void {
        $code = ApiTestCase::createList();
        $item = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Milch', $code, ['note' => '1 Liter']));
        $itemId = ItemNotesTestHelpers::intVal($item['id']);
        ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        $revived = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Milch', $code));
        expect($revived['id'])->toBe($item['id'])
            ->and($revived['note'])->toBe('1 Liter');
        ApiTestCase::request('PATCH', "/items/$itemId", ['json' => ['done' => true], 'headers' => ApiTestCase::h($code)]);
        $revived = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Milch', $code, ['note' => '2 Liter']));
        expect($revived['note'])->toBe('2 Liter');
    });

    it('test_patch_note — PATCH /items/{id} edits, clears and keeps the note', function (): void {
        $code = ApiTestCase::createList();
        $item = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Milch', $code, ['note' => '1 Liter']));
        $url = '/items/'.ItemNotesTestHelpers::intVal($item['id']);

        // Older clients send no note: it stays.
        $response = ApiTestCase::request('PATCH', $url, ['json' => ['text' => 'Hafermilch'], 'headers' => ApiTestCase::h($code)]);
        expect(ItemNotesTestHelpers::body($response)['note'])->toBe('1 Liter');
        $response = ApiTestCase::request('PATCH', $url, ['json' => ['note' => '2 Liter'], 'headers' => ApiTestCase::h($code)]);
        $body = ItemNotesTestHelpers::body($response);
        expect($response->status)->toBe(200)
            ->and($body['note'])->toBe('2 Liter')
            ->and($body['text'])->toBe('Hafermilch');
        $response = ApiTestCase::request('PATCH', $url, ['json' => ['note' => ''], 'headers' => ApiTestCase::h($code)]);
        expect(ItemNotesTestHelpers::body($response)['note'])->toBeNull();
        ApiTestCase::request('PATCH', $url, ['json' => ['note' => 'x'], 'headers' => ApiTestCase::h($code)]);
        $response = ApiTestCase::request('PATCH', $url, ['json' => ['note' => null], 'headers' => ApiTestCase::h($code)]);
        expect(ItemNotesTestHelpers::body($response)['note'])->toBeNull();
        $response = ApiTestCase::request('PATCH', $url, ['json' => ['note' => str_repeat('x', 1001)], 'headers' => ApiTestCase::h($code)]);
        expect($response->status)->toBe(400);
    });

    it('test_photo_items_have_notes — a photo item carries its note, and re-adding it by photo id after a delete restores the note', function (): void {
        $code = ApiTestCase::createList();
        $item = ItemNotesTestHelpers::firstCreated(ApiTestCase::uploadPhoto(
            ApiTestCase::JPEG,
            $code,
            ['text' => 'Hemd', 'note' => 'Größe L', 'persist' => 'true'],
        ));
        expect($item['note'])->toBe('Größe L');

        $itemId = ItemNotesTestHelpers::intVal($item['id']);
        ApiTestCase::request('DELETE', "/items/$itemId", ['headers' => ApiTestCase::h($code)]);
        // Undo of a removed photo item re-adds it with its note.
        $again = ItemNotesTestHelpers::firstCreated(ApiTestCase::addItem('Hemd', $code, [
            'photo_id' => ItemNotesTestHelpers::photoId($item), 'note' => 'Größe L',
        ]));
        expect($again['note'])->toBe('Größe L');
    });
});
