<?php

declare(strict_types=1);

namespace App\Codes;

/**
 * The canonical form of a list code, whatever spelling the user typed.
 *
 * The app and the CLI (Python) implement the same rules; keep them in sync.
 * Python reads a code as text, in which its str.split() ignores the Unicode
 * whitespace; a header value reaches it as latin-1 instead, one byte per
 * character, where NEL and NBSP are the single bytes 0x85 and 0xA0. The two
 * ways in therefore have a method each.
 */
final class CodeNormalizer
{
    /** The whitespace of Python's str.split(), as it stands in UTF-8 text. */
    private const TEXT_WHITESPACE = '\t\n\x0B\f\r\x1C\x1D\x1E\x1F \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /** The characters of that set which latin-1 has, as single bytes. */
    private const HEADER_WHITESPACE = [' ', "\t", "\n", "\r", "\x0B", "\x0C", "\x1C", "\x1D", "\x1E", "\x1F", "\x85", "\xA0"];

    /** Characters people confuse with digits when typing a code off a screen. */
    private const CONFUSABLES = ['o' => '0', 'i' => '1', 'l' => '1'];

    /**
     * Canonical form of a code in any spelling, in the text of a JSON body or
     * a URL path, or null if it is invalid. Bytes that are no UTF-8 make the
     * code invalid: the decoders of the Python API put U+FFFD in their place,
     * which is no code symbol.
     */
    public static function normalize(string $text): ?string
    {
        $parts = preg_split('/['.self::TEXT_WHITESPACE.']/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $parts) {
            return null;
        }

        return self::canonical(implode('', $parts));
    }

    /** Canonical form of a code in a request header, or null if it is invalid. */
    public static function normalizeHeader(string $value): ?string
    {
        return self::canonical(str_replace(self::HEADER_WHITESPACE, '', $value));
    }

    /** The code in lowercase without hyphens and with the confusables replaced, or null if it is none. */
    private static function canonical(string $code): ?string
    {
        $norm = strtr(strtolower(str_replace('-', '', $code)), self::CONFUSABLES);

        return strlen($norm) === CodeGenerator::LENGTH && strspn($norm, CodeGenerator::ALPHABET) === strlen($norm) ? $norm : null;
    }

    /** What the database stores for a normalized code. */
    public static function hashCode(string $normalized): string
    {
        return hash('sha256', $normalized);
    }
}
