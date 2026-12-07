<?php

declare(strict_types=1);

use App\Emoji\EmojiWords;
use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_emojis.py (wocheneinkauf-api-docker):
 *
 * - test_english_words (test_emojis.py:21)
 * - test_german_is_unchanged (test_emojis.py:39)
 *
 * Python `emojis.emoji_for(text)` -> `App\Emoji\EmojiResolver::emojiFor(string $text): ?string`,
 * a method of the `App\Emoji\EmojiResolver` service (plan: EmojiResolver over the
 * generated word data). The class does not exist yet. EmojiTestHelpers refers to
 * it by name, so the tests fail with an assertion that the class is missing.
 */

final class EmojiTestHelpers
{
    public const RESOLVER = 'App\Emoji\EmojiResolver';

    /** A service of the test container, by its id. */
    public static function service(string $id): object
    {
        return ApiTestCase::serviceContainer()->get($id);
    }

    /** The emoji of a text, or null when the table has none. */
    public static function emojiFor(string $text): mixed
    {
        Assert::assertTrue(class_exists(self::RESOLVER), self::RESOLVER.' does not exist');
        $resolver = EmojiTestHelpers::service(self::RESOLVER);

        $callback = [$resolver, 'emojiFor'];
        Assert::assertTrue(is_callable($callback), self::RESOLVER."::emojiFor() does not exist");

        return call_user_func($callback, $text);
    }
}

describe('test_emojis.py', function (): void {
    it('test_english_words — English words and their typos resolve to an emoji', function (): void {
        $words = [
            ['Beer', '🍺'],
            ['Bananas', '🍌'],
            ['Milk', '🥛'],
            ['Cheese', '🧀'],
            ['Eggs', '🥚'],
            ['Strawberries', '🍓'],
            ['Peanut butter', '🥜'],
            ['Toilet paper', '🧻'],
            ['Red onions', '🧅'],
            ['Cherry tomatoes', '🍅'],
            ['Greek yogurt', '🥛'],
            ['Chese', '🧀'],
            ['Strawbery', '🍓'],
        ];

        foreach ($words as [$text, $emoji]) {
            expect(EmojiTestHelpers::emojiFor($text))->toBe($emoji, $text);
        }
    });

    it('test_german_is_unchanged — German words, stems and compounds keep their emoji', function (): void {
        // English keys take no part in compounds: the German typos must not end
        // in "ale", "drink", "melon" or "salt".
        $words = [
            ['Bier', '🍺'],
            ['Beeren', '🫐'],
            ['Ananas', '🍍'],
            ['Vollmilch', '🥛'],
            ['Kirschtomaten', '🍅'],
            ['Emmentale', '🧀'],
            ['Hafedrink', '🌾'],
            ['Wassermelon', '🍉'],
            ['Feldsalt', '🥬'],
        ];

        foreach ($words as [$text, $emoji]) {
            expect(EmojiTestHelpers::emojiFor($text))->toBe($emoji, $text);
        }
    });
});

describe('App\Emoji\EmojiWords', function (): void {
    it('lists the 641 words sorted by casefolded word, with the hash Python pins', function (): void {
        $words = ApiTestCase::serviceContainer()->get(EmojiWords::class);
        $list = $words->words();

        $casefold = static fn (string $word): string => mb_convert_case($word, MB_CASE_FOLD, 'UTF-8');
        $titles = array_column($list, 'word');
        $sorted = $titles;
        usort($sorted, static fn (string $a, string $b): int => strcmp($casefold($a), $casefold($b)));

        expect($list)->toHaveCount(641)
            ->and($titles)->toBe($sorted)
            ->and(array_slice($list, 0, 3))->toBe([
                ['word' => 'Ale', 'emoji' => '🍺'],
                ['word' => 'Almond milk', 'emoji' => '🌰'],
                ['word' => 'Almonds', 'emoji' => '🥜'],
            ])
            ->and(array_slice($list, -2))->toBe([
                ['word' => 'Äpfel', 'emoji' => '🍎'],
                ['word' => 'Öl', 'emoji' => '🫗'],
            ])
            ->and($words->wordsHash())->toBe('3684f67e2dca7817');
    });
});
