<?php

declare(strict_types=1);

use App\Serializer\PythonJson;
use App\Tests\ApiTestCase;

/*
 * Receipt JSON contract of the store, pinned on App\Serializer\PythonJson.
 *
 * No pytest function compares these strings, so each test names the line in
 * app/store.py that depends on the format instead of a pytest function:
 *
 * - .pi/plans/port/plan.md:297 (decision 12): the exact string for one input
 * - app/store.py:794-812: transfer_item stores the request as a string and
 *   answers a retried transfer from the receipt only when the new string is
 *   the same. json.dumps(..., sort_keys=True) makes the string independent of
 *   the key order.
 * - app/store.py:901-903: original_json, result_json and photo_state_json are
 *   written with the same function. undo_transfer compares them as structures
 *   (app/store.py:925-935), so the string must decode back to the value.
 *
 * The expected strings are the output of CPython 3.14.10 for
 * json.dumps(value, sort_keys=True).
 */

/**
/**
 * Each case is the stored value with its keys in sorted order, because
 * assertSame() compares the key order of arrays too.
 *
 * @return array<int, array{0: array<mixed>, 1: string}>
 */
function pythonJsonCases(): array
{
    return [
        [
            [
                [
                    'author' => 'Alex',
                    'created_at' => 1700000000,
                    'done' => false,
                    'emoji' => null,
                    'id' => 3,
                    'note' => null,
                    'photo' => ['id' => 3, 'name' => '0123456789abcdef0123456789abcdef.jpg', 'thumb' => true],
                    'text' => 'Milch "fettarm" \ 3,5%',
                ],
                ['Milch', null],
                true,
            ],
            '[{"author": "Alex", "created_at": 1700000000, "done": false, "emoji": null, "id": 3, "note": null, "photo": {"id": 3, "name": "0123456789abcdef0123456789abcdef.jpg", "thumb": true}, "text": "Milch \\"fettarm\\" \\\\ 3,5%"}, ["Milch", null], true]',
        ],
        [
            [
                [
                    'id' => 1,
                    'text' => "a\tb\nc\rd\x01e\"f\\g/h",
                ],
                ["äöü € \u{2028} \u{2029} \u{007F}", "\u{1F349}"],
                false,
            ],
            '[{"id": 1, "text": "a\\tb\\nc\\rd\\u0001e\\"f\\\\g/h"}, ["\\u00e4\\u00f6\\u00fc \\u20ac \\u2028 \\u2029 \\u007f", "\\ud83c\\udf49"], false]',
        ],
        [
            [
                [
                    'emoji' => "\u{1F9C0}",
                    'id' => 2,
                    'note' => "2 Liter\nfettarm",
                    'text' => 'Käse',
                ],
                null,
                null,
                ['note' => "2 Liter\nfettarm"],
            ],
            '[{"emoji": "\\ud83e\\uddc0", "id": 2, "note": "2 Liter\\nfettarm", "text": "K\\u00e4se"}, null, null, {"note": "2 Liter\\nfettarm"}]',
        ],
    ];
}

/**
 * Reverses the key order of every associative array at every depth (lists keep
 * their order), so a canonical encoder has to sort its way out.
 *
 * @param array<mixed> $value
 *
 * @return array<mixed>
 */
function pythonJsonReverseKeys(array $value): array
{
    if (array_is_list($value)) {
        return $value;
    }

    $reversed = [];
    foreach (array_reverse($value, true) as $key => $item) {
        $reversed[$key] = is_array($item) ? pythonJsonReverseKeys($item) : $item;
    }

    return $reversed;
}

it('decision 12 — encode() sorts keys and escapes like Python json.dumps', function (): void {
    $snapshot = [
        'id' => 7,
        'text' => 'Milch',
        'emoji' => "\u{1F95B}",
        'created_at' => 1700000000,
        'author' => 'Ana',
        'done' => false,
        'photo' => null,
        'note' => 'frisch',
    ];

    $json = (new PythonJson())->encode([$snapshot, ['Milch', "\u{1F95B}"], null, ['note' => 'kalt']]);

    expect($json)->toBe('[{"author": "Ana", "created_at": 1700000000, "done": false, "emoji": "\ud83e\udd5b", "id": 7, "note": "frisch", "photo": null, "text": "Milch"}, ["Milch", "\ud83e\udd5b"], null, {"note": "kalt"}]');
});

it('app/store.py:794-812 — the request string does not depend on the key order of the snapshot', function (): void {
    $pythonJson = new PythonJson();

    $first = $pythonJson->encode([['id' => 7, 'text' => 'Milch', 'emoji' => null], ['Milch', null], true]);
    $again = $pythonJson->encode([['emoji' => null, 'text' => 'Milch', 'id' => 7], ['Milch', null], true]);

    expect($again)->toBe($first);
});

it('app/store.py:794-812 — the key order of the nested objects does not matter either', function (): void {
    [$sorted, $expected] = pythonJsonCases()[0];

    // The same value with every object's keys in reverse order, down to the photo.
    expect((new PythonJson())->encode(pythonJsonReverseKeys($sorted)))->toBe($expected);
});

it('app/store.py:901-903 — receipt strings decode back to the stored value', function (array $value, string $expected): void {
    $json = (new PythonJson())->encode($value);

    expect($json)->toBe($expected);
    ApiTestCase::assertSame($value, json_decode($json, true, 512, JSON_THROW_ON_ERROR));
})->with(pythonJsonCases());
