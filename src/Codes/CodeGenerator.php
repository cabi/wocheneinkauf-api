<?php

declare(strict_types=1);

namespace App\Codes;

/**
 * List codes: 128 random bits as Crockford Base32, lowercase.
 *
 * Only the hash of a code is stored (see CodeNormalizer), so a database leak
 * does not expose any list.
 */
final class CodeGenerator
{
    public const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';
    public const LENGTH = 26;

    private const GROUP = 4;

    /** A new random code in grouped form. */
    public static function generate(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(16)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        // 26 symbols take 130 bits, two more than the random 128: those stay zero.
        $bits .= '00';

        $symbols = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $symbols .= self::ALPHABET[(int) bindec(substr($bits, 5 * $i, 5))];
        }

        return self::format($symbols);
    }

    /** Grouped display form of a normalized code: a dash after every four symbols. */
    public static function format(string $normalized): string
    {
        return implode('-', str_split($normalized, self::GROUP));
    }
}
