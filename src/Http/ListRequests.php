<?php

declare(strict_types=1);

namespace App\Http;

use App\Emoji\EmojiResolver;
use App\Exception\ApiException;
use App\Links\LinkParser;

/**
 * The request rules of the list, item and photo routes: the small helpers of
 * app/main.py (normalize, normalize_author, split_bulk, check_length,
 * clean_note, resolve_text, list_name) and the label rule of rename_photo. A
 * helper returns the value the route stores, or throws the 400 the Python API
 * answers.
 *
 * @phpstan-import-type TextEmoji from \App\Store\Store
 */
final readonly class ListRequests
{
    private const MAX_ITEMS_PER_REQUEST = 50;
    private const MAX_TEXT_LENGTH = 200;
    private const MAX_TEXT_WITH_LINKS = 4000;
    private const MAX_NOTE_LENGTH = 1000;
    private const MAX_AUTHOR_LENGTH = 40;
    private const MAX_NAME_LENGTH = 60;

    /** Whitespace as Python's str.split() sees it: separators, ASCII whitespace, U+001C-U+001F and U+0085. */
    private const WHITESPACE = '[\p{Z}\s\x{1C}-\x{1F}\x{85}]';

    public function __construct(
        private LinkParser $links,
        private EmojiResolver $emoji,
    ) {
    }

    /** Collapses every run of whitespace to one space and removes it at both ends (Python's `normalize`). */
    public function normalize(string $raw): string
    {
        return self::trim(preg_replace('/' . self::WHITESPACE . '+/u', ' ', $raw) ?? $raw);
    }

    /** An author name: normalized and cut to 40 characters; null for no author (Python's `normalize_author`). */
    public function normalizeAuthor(?string $raw): ?string
    {
        $author = mb_substr($this->normalize($raw ?? ''), 0, self::MAX_AUTHOR_LENGTH, 'UTF-8');

        return $author === '' ? null : $author;
    }

    /**
     * The items of one text: split at commas, semicolons and line breaks
     * outside links, each item resolved from its label. At most 50 items
     * (Python's `split_bulk`).
     *
     * @return list<TextEmoji>
     */
    public function splitBulk(string $raw): array
    {
        $items = [];
        foreach ($this->links->splitBulkParts($raw) as $part) {
            $label = $this->normalize($part);
            if ($label === '') {
                continue;
            }

            $items[] = $this->emoji->resolve($label);
            if (\count($items) === self::MAX_ITEMS_PER_REQUEST) {
                break;
            }
        }

        return $items;
    }

    /** A text may be 200 characters long without its links, 4000 with them (Python's `check_length`). */
    public function checkLength(string $text): void
    {
        if (mb_strlen($this->links->stripLinks($text)) > self::MAX_TEXT_LENGTH || mb_strlen($text) > self::MAX_TEXT_WITH_LINKS) {
            throw ApiException::textTooLong();
        }
    }

    /** A note with Unix line breaks and no whitespace at the ends; null for no note (Python's `clean_note`). */
    public function cleanNote(?string $raw): ?string
    {
        $note = self::trim(str_replace(["\r\n", "\r"], "\n", $raw ?? ''));
        if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw ApiException::noteTooLong();
        }

        return $note === '' ? null : $note;
    }

    /**
     * The [text, emoji] pair of one text (Python's `resolve_text`): a text
     * without a word in it resolves to no text and no emoji.
     *
     * @return TextEmoji
     */
    public function resolveText(?string $raw): array
    {
        if ($raw === null || self::trim($raw) === '') {
            return ['', null];
        }

        return $this->emoji->resolve($this->normalize($raw));
    }

    /**
     * The [text, emoji] pair of a label, as Store::addPhotoItem() needs it to
     * resolve a photo's label.
     *
     * @return TextEmoji
     */
    public function resolve(string $label): array
    {
        return $this->emoji->resolve($label);
    }

    /** A list name: normalized and 1 to 60 characters long (Python's `list_name`). */
    public function listName(string $raw): string
    {
        $name = $this->normalize($raw);
        $length = mb_strlen($name);
        if ($length < 1 || $length > self::MAX_NAME_LENGTH) {
            throw ApiException::invalidName();
        }

        return $name;
    }

    /** A photo label: normalized and 1 to 200 characters long (Python's `rename_photo`). */
    public function label(string $raw): string
    {
        $label = $this->normalize($raw);
        $length = mb_strlen($label);
        if ($length < 1 || $length > self::MAX_TEXT_LENGTH) {
            throw ApiException::invalidLabel();
        }

        return $label;
    }

    private static function trim(string $raw): string
    {
        return preg_replace('/^' . self::WHITESPACE . '+|' . self::WHITESPACE . '+$/u', '', $raw) ?? $raw;
    }
}
