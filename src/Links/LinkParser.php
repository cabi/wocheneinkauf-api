<?php

declare(strict_types=1);

namespace App\Links;

use RuntimeException;

/**
 * Links in item texts and notes.
 *
 * The Android app (ItemLinks.kt) and the browser client (item-links.ts)
 * implement the same rules; keep them in sync with app/links.py.
 */
final readonly class LinkParser
{
    /**
     * The characters Python's \s matches (the whitespace of str.split()), named one by one:
     * PCRE's \s counts U+180E, which Python does not.
     */
    private const WHITESPACE = '\t\n\x0B\f\r\x1C\x1D\x1E\x1F \x85\xA0\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /**
     * Scheme and at least one host character; ends at whitespace or a quote/angle bracket.
     * The lookbehind is Python's \b before the scheme: no letter, number or underscore.
     */
    private const URL = '~(?<![\p{L}\p{N}_])https?://[^'.self::WHITESPACE.'<>"\'/?#.][^'.self::WHITESPACE.'<>"\']*~iu';
    private const TRAILING = '.,;:!?';
    private const PAIRS = [')' => '(', ']' => '[', '}' => '{'];

    /** The first http(s) URL in the text, or null. */
    public function firstLink(string $text): ?string
    {
        foreach ($this->linkSpans($text) as [$start, $end]) {
            return substr($text, $start, $end - $start);
        }

        return null;
    }

    /** The item's link: the note's first link, else the text's. */
    public function itemLink(string $text, ?string $note): ?string
    {
        return $this->firstLink($note ?? '') ?? $this->firstLink($text);
    }

    /** The text without any link, whitespace collapsed. */
    public function stripLinks(string $text): string
    {
        $pieces = [];
        $position = 0;
        foreach ($this->linkSpans($text) as [$start, $end]) {
            $pieces[] = substr($text, $position, $start - $position);
            $position = $end;
        }
        $pieces[] = substr($text, $position);

        return $this->collapseWhitespace(implode(' ', $pieces));
    }

    /**
     * Splits bulk input on commas, semicolons and newlines outside links.
     * Empty parts are dropped.
     *
     * @return list<string>
     */
    public function splitBulkParts(string $raw): array
    {
        $parts = [];
        $current = '';
        $position = 0;
        $spans = $this->linkSpans($raw);
        // The end of the input closes the last part.
        $spans[] = [strlen($raw), strlen($raw)];

        foreach ($spans as [$start, $end]) {
            // Python: re.split(r"[,;\n]+", ...). A run of separators leaves empty parts, which are dropped below.
            $pieces = explode("\n", str_replace([',', ';'], "\n", substr($raw, $position, $start - $position)));
            $current .= array_shift($pieces);
            foreach ($pieces as $piece) {
                $parts[] = $current;
                $current = $piece;
            }
            $current .= substr($raw, $start, $end - $start);
            $position = $end;
        }
        $parts[] = $current;

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Byte offsets (start, end) of every link in the text, in order.
     *
     * @return list<array{int, int}>
     */
    private function linkSpans(string $text): array
    {
        preg_match_all(self::URL, $text, $matches, PREG_OFFSET_CAPTURE);

        $spans = [];
        foreach ($matches[0] as [$url, $start]) {
            $url = $this->trimTrailingPunctuation($url);
            if ($this->hasHost($url)) {
                $spans[] = [$start, $start + strlen($url)];
            }
        }

        return $spans;
    }

    /** Whether anything follows the scheme: "https://," loses its only host character to the trimming. */
    private function hasHost(string $url): bool
    {
        [, $rest] = explode('://', $url, 2);

        return $rest !== '';
    }

    /** Drops punctuation and closing brackets without an opener from the end of a link. */
    private function trimTrailingPunctuation(string $url): string
    {
        while ($url !== '' && $this->isTrailing($url)) {
            $url = substr($url, 0, -1);
        }

        return $url;
    }

    /** Whether the last character is not part of the link: punctuation, or a closing bracket with no opener in the url. */
    private function isTrailing(string $url): bool
    {
        $last = substr($url, -1);
        $opener = self::PAIRS[$last] ?? null;

        if ($opener !== null) {
            return substr_count($url, $last) > substr_count($url, $opener);
        }

        return str_contains(self::TRAILING, $last);
    }

    /** Every run of whitespace becomes one space; the ends are trimmed. */
    private function collapseWhitespace(string $text): string
    {
        $collapsed = preg_replace('/['.self::WHITESPACE.']+/u', ' ', $text) ?? throw new RuntimeException(preg_last_error_msg());

        return trim($collapsed);
    }
}
