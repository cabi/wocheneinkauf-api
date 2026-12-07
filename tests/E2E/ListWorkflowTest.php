<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;

/*
 * The lists come from a small shared pool (list creation is limited per IP),
 * so the tests compare revisions relative to the start of each test.
 */
describe('a list', function () {
    /*
     * Original README "Bulk mode": "Tomaten, Käse, Milch" becomes three items
     * with emojis. README "Cleanup": checked items are cleared after the
     * shopping trip. Original README "API": every write moves the revision.
     */
    it('starts a list, fills it in bulk and goes shopping', function () {
        $code = E2ETestCase::list();
        $start = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($start, 200);
        expect(E2ETestCase::items($start))->toBe([]);
        expect($start->json['photos'])->toBe([]);

        $revision = E2ETestCase::revision($start);

        $bulk = E2ETestCase::request('POST', '/items', [
            'json' => ['text' => "Tomaten, Käse;\nMilch", 'author' => '  Anna  '],
            'headers' => E2ETestCase::h($code),
        ]);

        E2ETestCase::assertStatusCode($bulk, 200);
        expect(array_map(static fn (array $item): array => [$item['text'], $item['emoji'], $item['author']], E2ETestCase::created($bulk)))->toBe([
            ['Tomaten', '🍅', 'Anna'],
            ['Käse', '🧀', 'Anna'],
            ['Milch', '🥛', 'Anna'],
        ]);
        expect($bulk->json['skipped'])->toBe(0);
        expect(E2ETestCase::revision($bulk))->toBe($revision + 1);

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);
        E2ETestCase::assertStatusCode($list, 200);

        $items = E2ETestCase::items($list);

        expect(array_keys($items[0]))->toBe(['id', 'text', 'emoji', 'created_at', 'author', 'done', 'photo', 'link', 'note', 'rev']);
        expect($items[0]['done'])->toBeFalse();
        expect($items[0]['photo'])->toBeNull();
        expect($items[0]['link'])->toBeNull();
        expect(E2ETestCase::revision($list))->toBe($revision + 1);

        // The shopping trip: items are checked off one by one.
        [$tomatoes, $cheese, $milk] = $items;

        foreach ([[$tomatoes, $revision + 2], [$milk, $revision + 3]] as [$item, $expected]) {
            $checked = E2ETestCase::request('PATCH', '/items/'.E2ETestCase::intVal($item['id']), ['json' => ['done' => true], 'headers' => E2ETestCase::h($code)]);

            E2ETestCase::assertStatusCode($checked, 200);
            expect($checked->json['done'])->toBeTrue();
            expect($checked->json['rev'])->toBe($expected);
        }

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect(array_map(static fn (array $item): mixed => $item['done'], E2ETestCase::items($list)))->toBe([true, false, true]);
        expect(E2ETestCase::revision($list))->toBe($revision + 3);

        // Clearing the done items leaves the open ones and their revisions untouched.
        $cleared = E2ETestCase::request('DELETE', '/items', ['query' => ['done' => 'true'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($cleared, 200);
        expect($cleared->json)->toBe(['ok' => true, 'removed' => 2, 'revision' => $revision + 4]);

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect(E2ETestCase::texts($list))->toBe(['Käse']);
        expect(E2ETestCase::items($list)[0]['rev'])->toBe($cheese['rev']);
        expect(E2ETestCase::revision($list))->toBe($revision + 4);

        // Nothing done, nothing removed, no new revision.
        $again = E2ETestCase::request('DELETE', '/items', ['query' => ['done' => 'true'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($again, 200);
        expect($again->json)->toBe(['ok' => true, 'removed' => 0, 'revision' => $revision + 4]);
    });

    /*
     * Original README "Lists and codes": a code has 26 characters in six
     * groups of four and a final group of two.
     */
    it('creates a list with a code in the grouped form', function () {
        $created = E2ETestCase::request('POST', '/lists', ['json' => ['name' => 'Urlaub']]);

        E2ETestCase::assertStatusCode($created, 201);
        expect(array_keys($created->json))->toBe(['code', 'name']);
        expect($created->json['name'])->toBe('Urlaub');
        expect($created->json['code'])->toMatch(E2ETestCase::CODE_RE);
    });

    /*
     * Original README "Bulk mode": an emoji typed anywhere wins, duplicates
     * are ignored. README "API": the link is the first URL of the note or the
     * text, and a link inside a text does not split the item.
     */
    it('resolves emojis, keeps a link inside an item and skips duplicates', function () {
        $code = E2ETestCase::list();
        $text = 'Tomaten https://shop.de/tomaten?x=1,2 und https://b.de/milch';

        $bulk = E2ETestCase::request('POST', '/items', ['json' => ['text' => $text.", 🍕 Pizza, Käse\nMilch", 'author' => 'Anna'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($bulk, 200);
        expect(array_map(static fn (array $item): array => [$item['text'], $item['emoji'], $item['link']], E2ETestCase::created($bulk)))->toBe([
            [$text, '🍅', 'https://shop.de/tomaten?x=1,2'],
            ['Pizza', '🍕', null],
            ['Käse', '🧀', null],
            ['Milch', '🥛', null],
        ]);

        $typed = E2ETestCase::request('POST', '/items', ['json' => ['text' => '🍜 Suppe'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($typed, 200);

        expect(array_map(static fn (array $item): array => [$item['text'], $item['emoji']], E2ETestCase::created($typed)))->toBe([['Suppe', '🍜']]);

        $onlyLink = E2ETestCase::request('POST', '/items', ['json' => ['text' => 'https://x.de/milch'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($onlyLink, 200);

        expect(E2ETestCase::created($onlyLink)[0]['emoji'])->toBeNull();

        // Case-insensitive duplicates are skipped; the duplicate check ignores links.
        $duplicates = E2ETestCase::request('POST', '/items', ['json' => ['text' => 'TOMATEN UND, käse https://k.de, Milch'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($duplicates, 200);
        expect($duplicates->json['created'])->toBe([]);
        expect($duplicates->json['skipped'])->toBe(3);

        // Editing the text replaces the link with the first one in the new text.
        $item = E2ETestCase::created($bulk)[0];
        $renamed = E2ETestCase::request('PATCH', '/items/'.E2ETestCase::intVal($item['id']), ['json' => ['text' => 'Tomaten https://c.de'], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($renamed, 200);
        expect($renamed->json['link'])->toBe('https://c.de');
    });

    /*
     * Original README "API": PATCH /list renames the list; the name is
     * trimmed and must have 1 to 60 characters.
     */
    it('can be renamed', function () {
        $code = E2ETestCase::list();
        $before = E2ETestCase::revision(E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]));

        $renamed = E2ETestCase::request('PATCH', '/list', ['json' => ['name' => ' Urlaub '], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($renamed, 200);
        expect($renamed->json)->toBe(['name' => 'Urlaub', 'revision' => $before + 1]);

        $list = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($list, 200);

        expect($list->json['name'])->toBe('Urlaub');
        expect(E2ETestCase::revision($list))->toBe($before + 1);

        $tooLong = E2ETestCase::request('PATCH', '/list', ['json' => ['name' => str_repeat('x', 61)], 'headers' => E2ETestCase::h($code)]);

        E2ETestCase::assertStatusCode($tooLong, 400);
        E2ETestCase::assertDetail($tooLong, 'name must be 1-60 characters');
    });
});
