<?php

declare(strict_types=1);

namespace App\Codes;

/**
 * The canonical form of a list code, whatever spelling the user typed.
 *
 * The app and the CLI (Python) implement the same rules; keep them in sync.
 */
final class CodeNormalizer
{
    /** Ignored wherever they appear in a typed code: ASCII whitespace (U+001C to U+001F included, as in Python) and hyphens. */
    private const SPACING = [' ', "\t", "\n", "\r", "\x0B", "\x0C", "\x1C", "\x1D", "\x1E", "\x1F", '-'];

    /** Characters people confuse with digits when typing a code off a screen. */
    private const CONFUSABLES = ['o' => '0', 'i' => '1', 'l' => '1'];

    /** Canonical form of a code in any spelling, or null if it is invalid. */
    public static function normalize(string $raw): ?string
    {
        $norm = strtr(str_replace(self::SPACING, '', strtolower($raw)), self::CONFUSABLES);

        $alphabetOnly = strspn($norm, CodeGenerator::ALPHABET) === strlen($norm);
        if (strlen($norm) !== CodeGenerator::LENGTH || ! $alphabetOnly) {
            return null;
        }

        return $norm;
    }

    /** What the database stores for a normalized code. */
    public static function hashCode(string $normalized): string
    {
        return hash('sha256', $normalized);
    }
}
