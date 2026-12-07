<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\ApiResponse;
use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_api.py (wocheneinkauf-api-docker):
 *
 * - test_words_for_autocompletion (test_api.py:84)
 * - test_words_pin (no Python counterpart)
 *
 * test_words_pin pins the word table to the Python table, as plan decision 7
 * asks: hash 3684f67e2dca7817, 641 words, and the emoji of a few words.
 */

final class WordsTestHelpers
{
    /**
     * The words of a /words body as word => emoji.
     *
     * @return array<string, string>
     */
    public static function map(ApiResponse $response): array
    {
        $body = $response->json;
        $words = $body['words'] ?? null;
        Assert::assertIsArray($words, 'the /words body has no words list');

        $map = [];
        foreach ($words as $word) {
            Assert::assertIsArray($word, 'a word entry is not an object');
            Assert::assertIsString($word['word'] ?? null, 'a word entry has no word');
            Assert::assertIsString($word['emoji'] ?? null, 'a word entry has no emoji');
            $map[$word['word']] = $word['emoji'];
        }

        return $map;
    }

    /** The number of entries in a /words body. */
    public static function entryCount(ApiResponse $response): int
    {
        $words = $response->json['words'] ?? null;
        Assert::assertIsArray($words, 'the /words body has no words list');

        return count($words);
    }
}

describe('test_api.py', function (): void {
    it('test_words_for_autocompletion — /words returns the emoji table that /info hashes', function (): void {
        $response = ApiTestCase::request('GET', '/words');
        $info = ApiTestCase::request('GET', '/info');

        expect($response->json['hash'] ?? null)->toBe($info->json['words_hash'] ?? null);

        Assert::assertArrayHasKey('hash', $response->json);
        Assert::assertArrayHasKey('words_hash', $info->json);
        expect($response->json['hash'])->toBe($info->json['words_hash']);

        $words = WordsTestHelpers::map($response);
        expect($words['Tomaten'] ?? null)->toBe('🍅')
            ->and($words['Passierte Tomaten'] ?? null)->toBe('🍅')
            ->and($words['Tomato paste'] ?? null)->toBe('🥫')
            ->and($words['Whisky'] ?? null)->toBe('🥃');

        // One entry per word, whatever the table.
        $folded = array_map('mb_strtolower', array_keys($words));
        expect($words)->toHaveCount(WordsTestHelpers::entryCount($response))
            ->and(array_unique($folded))->toHaveCount(count($words));
    });

    it('test_words_pin — the word table is the pinned Python table', function (): void {
        $response = ApiTestCase::request('GET', '/words');

        expect($response->json['hash'] ?? null)->toBe('3684f67e2dca7817');

        $words = WordsTestHelpers::map($response);
        expect($words)->toHaveCount(641)
            ->and($words['Ale'] ?? null)->toBe('🍺')
            ->and($words['Almond milk'] ?? null)->toBe('🌰')
            ->and($words['Almonds'] ?? null)->toBe('🥜')
            ->and($words['Alufolie'] ?? null)->toBe('🧻')
            ->and($words['Amaretto'] ?? null)->toBe('🥃')
            ->and($words['Champagner'] ?? null)->toBe('🍾');
    });
});
