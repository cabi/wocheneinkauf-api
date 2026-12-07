<?php

declare(strict_types=1);

namespace App\Emoji;

/**
 * The word list of GET /words and its hash: the first 16 hex digits of the
 * SHA-256 over the list as JSON with sorted keys. Port of app/emojis.py
 * _word_list() and WORDS_HASH.
 *
 * tools/generate-emoji-data.php puts the same hash into the header of the
 * data file and requires this class to compute it.
 */
final readonly class EmojiWords
{
    /** @var list<array{word: string, emoji: string}> */
    private array $words;

    private string $hash;

    public function __construct()
    {
        /** @var array{emoji: array<string, string>, english: array<string, string>, fallback: array<string, string>, fallback_english: array<string, string>} $tables */
        $tables = require __DIR__ . '/data/words.php';
        $this->words = self::fromTables($tables);
        $this->hash = self::hashOf($this->words);
    }

    /** @return list<array{word: string, emoji: string}> */
    public function words(): array
    {
        return $this->words;
    }

    public function wordsHash(): string
    {
        return $this->hash;
    }

    /**
     * The tables as the list shows them: every word once, German nouns
     * capitalized ("Vollmilch") and other words with a capital first letter
     * ("Almond milk"), sorted by the casefolded word. The first table that has
     * a word wins.
     *
     * @param array{emoji: array<string, string>, english: array<string, string>, fallback: array<string, string>, fallback_english: array<string, string>} $tables
     *
     * @return list<array{word: string, emoji: string}>
     */
    public static function fromTables(array $tables): array
    {
        $words = [];
        foreach (['emoji' => true, 'fallback' => true, 'english' => false, 'fallback_english' => false] as $name => $german) {
            foreach ($tables[$name] as $key => $emoji) {
                $word = $german
                    ? mb_convert_case($key, MB_CASE_TITLE, 'UTF-8')
                    : mb_strtoupper(mb_substr($key, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($key, 1, null, 'UTF-8');
                $words[mb_convert_case($word, MB_CASE_FOLD, 'UTF-8')] ??= ['word' => $word, 'emoji' => $emoji];
            }
        }
        ksort($words, SORT_STRING);

        return array_values($words);
    }

    /**
     * The hash over json.dumps(list, ensure_ascii=False, sort_keys=True), the
     * string Python hashes.
     *
     * @param list<array{word: string, emoji: string}> $words
     *
     * @throws \JsonException
     */
    public static function hashOf(array $words): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;
        $entries = array_map(
            /**
             * @param array{word: string, emoji: string} $word
             */
            static fn (array $word): string => sprintf('{"emoji": %s, "word": %s}', json_encode($word['emoji'], $flags), json_encode($word['word'], $flags)),
            $words
        );

        return substr(hash('sha256', '[' . implode(', ', $entries) . ']'), 0, 16);
    }
}
