<?php

declare(strict_types=1);

namespace App\Emoji;

use App\Links\LinkParser;

/**
 * The emoji of an item, by its text. Port of app/emojis.py.
 *
 * An item is looked up as a known word, then as the longest known German word
 * it ends with, then, for typos, as the nearest known word when that is the
 * only one that close. The words come from src/Emoji/data/words.php.
 */
final readonly class EmojiResolver
{
    /** A code point that starts an emoji: the ranges of app/emojis.py _EMOJI_START. */
    private const START = '[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]';
    /** A skin tone or the variation selector 16. */
    private const MODIFIER = '[\x{FE0F}\x{1F3FB}-\x{1F3FF}]';
    /** An emoji: a flag (one or two regional indicators) or a start code point with its modifiers and the emojis joined to it by a ZWJ. */
    private const EMOJI = '~[\x{1F1E6}-\x{1F1FF}]{1,2}|' . self::START . '(?:' . self::MODIFIER . '|\x{200D}' . self::START . ')*~u';

    /** @var array<string, string> the words with an emoji of their own, German and English */
    private array $words;
    /** @var array<string, string> the category emoji of the other known words */
    private array $fallbacks;
    /** @var array<string, string> the words by umlaut-free spelling */
    private array $foldedWords;
    /** @var array<string, string> the fallbacks by umlaut-free spelling */
    private array $foldedFallbacks;
    /** @var array<string, string> the German words of at least three letters, longest first: the words an item can end with; English words take no part in compounds */
    private array $germanEnds;
    /** @var array<string, string> the German fallbacks the same way */
    private array $germanFallbackEnds;

    public function __construct(private LinkParser $linkParser)
    {
        /** @var array{emoji: array<string, string>, english: array<string, string>, fallback: array<string, string>, fallback_english: array<string, string>} $data */
        $data = require __DIR__ . '/data/words.php';
        $words = array_merge($data['emoji'], $data['english']);
        $fallbacks = array_merge($data['fallback'], $data['fallback_english']);

        $this->words = $words;
        $this->foldedWords = $this->foldedTable($words);
        $this->germanEnds = $this->compoundEnds($data['emoji']);
        $this->fallbacks = $fallbacks;
        $this->foldedFallbacks = $this->foldedTable($fallbacks);
        $this->germanFallbackEnds = $this->compoundEnds($data['fallback']);
    }

    /** The emoji of an item, or null when its text is not recognized. */
    public function emojiFor(string $text): ?string
    {
        $normalized = $this->normalize($text);
        if ($normalized === '') {
            return null;
        }

        return $this->exact($normalized, $this->words, $this->foldedWords, $this->germanEnds)
            ?? $this->exact($normalized, $this->fallbacks, $this->foldedFallbacks, $this->germanFallbackEnds)
            ?? $this->fuzzy($normalized);
    }

    /**
     * The text to store and the emoji for user input. A typed emoji is taken
     * out of the text so it does not show twice; an item that is only an
     * emoji keeps it as its text. Links stay in the text, and words inside
     * them pick no emoji.
     *
     * @return array{0: string, 1: ?string}
     */
    public function resolve(string $label): array
    {
        [$typed, $rest] = $this->splitEmoji($label);
        if ($typed !== null) {
            return [$rest !== '' ? $rest : $typed, $typed];
        }

        return [$label, $this->emojiFor($this->linkParser->stripLinks($label))];
    }

    /**
     * The text in lower case, without leading characters that no word starts
     * with, and with single spaces.
     */
    private function normalize(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $withoutLead = preg_replace('/^[^0-9a-zäöüß]+/u', '', $lower) ?? '';
        $singleSpaced = preg_replace('/\s+/u', ' ', $withoutLead) ?? '';

        return trim($singleSpaced, ' ');
    }

    /**
     * The same table keyed by the umlaut-free spelling of its words.
     *
     * @param array<string, string> $table
     *
     * @return array<string, string>
     */
    private function foldedTable(array $table): array
    {
        return array_combine(array_map(self::fold(...), array_keys($table)), array_values($table));
    }

    /** Umlaut-free spelling, for keyboards and typists that skip them. */
    private static function fold(string $word): string
    {
        return str_replace(['ä', 'ö', 'ü', 'ß'], ['a', 'o', 'u', 'ss'], $word);
    }

    /**
     * The emoji of a word, of one of its plural or singular forms, or of the
     * same with the umlauts left out.
     *
     * @param array<string, string> $table
     * @param array<string, string> $foldedTable
     */
    private function lookupWord(string $word, array $table, array $foldedTable): ?string
    {
        return $this->lookupStem($word, $table) ?? $this->lookupStem(self::fold($word), $foldedTable);
    }

    /**
     * The emoji of the first of the word's plural and singular forms that is
     * known: "tomaten" -> "tomate", "birne" -> "birnen".
     *
     * @param array<string, string> $table
     */
    private function lookupStem(string $word, array $table): ?string
    {
        return $table[$word]
            ?? $table[$word . 'n']
            ?? $table[$word . 'en']
            ?? $table[$word . 's']
            ?? $table[rtrim($word, 'n')]
            ?? $table[rtrim($word, 's')]
            ?? null;
    }

    /**
     * The words of at least three letters, longest first. Keys shorter than
     * three letters ("ei", "öl") would match far too much. Of equal length the
     * words keep the order of the table.
     *
     * @param array<string, string> $table
     *
     * @return array<string, string>
     */
    private function compoundEnds(array $table): array
    {
        $length = static fn (string $word): int => mb_strlen($word, 'UTF-8');
        $words = array_filter(array_keys($table), static fn (string $word): bool => $length($word) >= 3);
        usort($words, static fn (string $a, string $b): int => $length($b) <=> $length($a));

        $ends = [];
        foreach ($words as $word) {
            $ends[$word] = $table[$word];
        }

        return $ends;
    }

    /**
     * The emoji of the longest known word that the item ends with and that is
     * shorter than the item: "kirschtomaten" -> "tomaten". Of equally long
     * words the first one wins.
     *
     * @param array<string, string> $longestFirst the words by length, longest first
     */
    private function lookupCompound(string $word, array $longestFirst): ?string
    {
        $length = mb_strlen($word, 'UTF-8');
        foreach ($longestFirst as $key => $emoji) {
            if (mb_strlen($key, 'UTF-8') < $length && str_ends_with($word, $key)) {
                return $emoji;
            }
        }

        return null;
    }

    /**
     * The emoji of a text that is a known word (or a form of one) or that
     * ends with a known German word. The whole text is tried first, then its
     * words from the last to the first.
     *
     * @param array<string, string> $table
     * @param array<string, string> $foldedTable
     * @param array<string, string> $ends the German part of the table, longest first
     */
    private function exact(string $text, array $table, array $foldedTable, array $ends): ?string
    {
        $words = array_reverse($this->splitWords($text));
        foreach ([$text, ...$words] as $candidate) {
            $emoji = $this->lookupWord($candidate, $table, $foldedTable);
            if ($emoji !== null) {
                return $emoji;
            }
        }
        $joined = str_replace([' ', '-'], '', $text);
        foreach ([$joined, ...$words] as $candidate) {
            $emoji = $this->lookupCompound($candidate, $ends);
            if ($emoji !== null) {
                return $emoji;
            }
        }

        return null;
    }

    /**
     * The emoji of the nearest known word for a typo, when it is the only one
     * within edit distance 1 (2 for words of eight letters or more). Words
     * shorter than five letters are too easy to confuse ("brei"/"brie") and
     * are skipped.
     */
    private function fuzzy(string $text): ?string
    {
        foreach (array_unique([$text, ...array_reverse($this->splitWords($text))]) as $candidate) {
            $length = mb_strlen($candidate, 'UTF-8');
            if ($length < 5) {
                continue;
            }
            $emoji = $this->nearest($candidate, $length < 8 ? 1 : 2);
            if ($emoji !== null) {
                return $emoji;
            }
        }

        return null;
    }

    /**
     * The one emoji of the known words within the edit distance, or null when
     * there is none or several emojis are that close.
     */
    private function nearest(string $candidate, int $limit): ?string
    {
        $letters = mb_str_split($candidate, 1, 'UTF-8');
        // The smallest distance so far: the limit until a word lies within it.
        $best = $limit;
        $emojis = [];
        foreach ([$this->words, $this->fallbacks] as $table) {
            foreach ($table as $key => $emoji) {
                if (mb_strlen($key, 'UTF-8') < 5) {
                    continue;
                }
                $distance = $this->distance($letters, mb_str_split($key, 1, 'UTF-8'), $limit);
                if ($distance > $best) {
                    continue;
                }
                if ($distance < $best) {
                    $best = $distance;
                    $emojis = [];
                }
                $emojis[$emoji] = true;
            }
        }


        return count($emojis) === 1 ? array_key_first($emojis) : null;
    }

    /**
     * The optimal string alignment distance (a swap of two letters counts 1)
     * between two words, or limit + 1 as soon as the distance must exceed the
     * limit.
     *
     * @param list<string> $a one code point per element
     * @param list<string> $b one code point per element
     */
    private function distance(array $a, array $b, int $limit): int
    {
        $lengthA = count($a);
        $lengthB = count($b);
        if (abs($lengthA - $lengthB) > $limit) {
            return $limit + 1;
        }
        $prev2 = [];
        $prev = range(0, $lengthB);
        for ($i = 1; $i <= $lengthA; $i++) {
            $cur = $this->distanceRow($a, $b, $prev, $prev2, $i);
            if (min($cur) > $limit) {
                return $limit + 1;
            }
            [$prev2, $prev] = [$prev, $cur];
        }

        return $prev[$lengthB];
    }

    /**
     * Row $i of the distance matrix: the distances between the first $i code
     * points of $a and each prefix of $b.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @param list<int> $prev the row before
     * @param list<int> $prev2 the row before that, empty for $i = 1
     *
     * @return non-empty-list<int>
     */
    private function distanceRow(array $a, array $b, array $prev, array $prev2, int $i): array
    {
        $lengthB = count($b);
        $row = [];
        $left = $i;
        $row[] = $left;
        for ($j = 1; $j <= $lengthB; $j++) {
            $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
            $value = min($prev[$j] + 1, $left + 1, $prev[$j - 1] + $cost);
            if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                $value = min($value, $prev2[$j - 2] + 1);
            }
            $row[] = $value;
            $left = $value;
        }

        return $row;
    }

    /**
     * The words of a text: the runs of characters between whitespace and
     * hyphens.
     *
     * @return list<string>
     */
    private function splitWords(string $text): array
    {
        preg_match_all('/[^\s-]+/u', $text, $matches);

        return $matches[0];
    }

    /**
     * The first emoji anywhere in a text and the text without it. Skin tones,
     * the variation selector, ZWJ families (👨‍👩‍👧) and flags (🇩🇪) stay
     * together; further emojis stay in the text.
     *
     * @return array{0: ?string, 1: string}
     */
    private function splitEmoji(string $text): array
    {
        if (preg_match(self::EMOJI, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [null, $text];
        }
        [$emoji, $offset] = $match[0];
        $rest = substr($text, 0, $offset) . ' ' . substr($text, $offset + strlen($emoji));

        return [$emoji, trim(preg_replace('/\s+/u', ' ', $rest) ?? '', ' ')];
    }
}
