<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_codes.py (wocheneinkauf-api-docker):
 *
 * - test_generate_grouped_form (test_codes.py:8)
 * - test_generate_is_random (test_codes.py:13)
 * - test_generate_last_two_bits_zero (test_codes.py:17)
 * - test_roundtrip (test_codes.py:23)
 * - test_normalize_confusables_case_dashes_whitespace (test_codes.py:32)
 * - test_normalize_invalid (test_codes.py:43)
 * - test_format_groups (test_codes.py:54)
 * - test_hash_code (test_codes.py:58)
 *
 * Python module `app.codes` (functions) -> two PHP classes with static methods:
 *
 * - App\Codes\CodeGenerator::generate(): string, the grouped form
 * - App\Codes\CodeGenerator::format(string $normalized): string
 * - App\Codes\CodeNormalizer::normalize(string $raw): ?string
 * - App\Codes\CodeNormalizer::hashCode(string $normalized): string, sha256 hex
 *
 * The classes do not exist yet. CodesTestHelpers holds their names as strings,
 * so PHPStan passes and the tests fail with "Class ... not found". Phase 3 can
 * replace the string calls with direct ones.
 */

final class CodesTestHelpers
{
    public const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';
    public const GENERATOR = 'App\Codes\CodeGenerator';
    public const NORMALIZER = 'App\Codes\CodeNormalizer';

    /** A value that must be a string (generate() returns mixed until the class exists). */
    public static function asString(mixed $value): string
    {
        Assert::assertIsString($value, 'generate() did not return a string');

        return $value;
    }

    /** The last symbol of a code in grouped form. */
    public static function lastSymbol(mixed $code): string
    {
        Assert::assertIsString($code, 'generate() did not return a string');

        return substr($code, -1);
    }
}

describe('test_codes.py', function (): void {
    it('test_generate_grouped_form — a generated code has six groups of four symbols and one of two', function (): void {
        expect(CodesTestHelpers::GENERATOR::generate())->toMatch('/^'.ApiTestCase::CODE_RE.'$/');
    });

    it('test_generate_is_random — 100 generated codes are 100 different codes', function (): void {
        $codes = [];
        for ($i = 0; $i < 100; $i++) {
            $codes[] = CodesTestHelpers::asString(CodesTestHelpers::GENERATOR::generate());
        }

        expect(array_unique($codes))->toHaveCount(100);
    });

    it('test_generate_last_two_bits_zero — the last symbol of a code carries two zero bits', function (): void {
        // 128 bit in 26 symbols (130 bit): the last symbol carries 2 zero bits.
        for ($i = 0; $i < 50; $i++) {
            $index = strpos(CodesTestHelpers::ALPHABET, CodesTestHelpers::lastSymbol(CodesTestHelpers::GENERATOR::generate()));
            Assert::assertNotFalse($index, 'the last symbol is not in the alphabet');
            expect($index % 4)->toBe(0);
        }
    });

    it('test_roundtrip — a generated code normalizes and formats back to itself', function (): void {
        for ($i = 0; $i < 50; $i++) {
            $code = CodesTestHelpers::GENERATOR::generate();
            $normalized = CodesTestHelpers::NORMALIZER::normalize($code);

            expect($normalized)->not->toBeNull()
                ->and($normalized)->toHaveLength(26);
            Assert::assertIsString($normalized, 'normalize() did not return a string');

            expect(CodesTestHelpers::GENERATOR::format($normalized))->toBe($code)
                ->and(CodesTestHelpers::NORMALIZER::normalize($normalized))->toBe($normalized);
        }
    });

    it('test_normalize_confusables_case_dashes_whitespace — normalize accepts any spelling of a code', function (): void {
        $norm = '0123456789abcdefghjkmnpqrs';
        $normalize = CodesTestHelpers::NORMALIZER;

        expect($normalize::normalize($norm))->toBe($norm)
            ->and($normalize::normalize(" O123-456 7\t89AB-CDEF-GHJK-MNPQ-RS\n"))->toBe($norm)
            ->and($normalize::normalize('o'.substr($norm, 1)))->toBe($norm)
            ->and($normalize::normalize('0I'.substr($norm, 2)))->toBe('01'.substr($norm, 2))
            ->and($normalize::normalize('0L'.substr($norm, 2)))->toBe('01'.substr($norm, 2))
            ->and($normalize::normalize('0l'.substr($norm, 2)))->toBe('01'.substr($norm, 2));
    });

    it('test_normalize_invalid — codes of the wrong length or with unknown symbols do not normalize', function (): void {
        $zeros = str_repeat('0', 25);
        $invalid = ['', 'abc', str_repeat('0', 25), str_repeat('0', 27), 'u'.$zeros, $zeros.'!', $zeros.'ä'];

        foreach ($invalid as $raw) {
            // u is not in the Crockford alphabet.
            expect(CodesTestHelpers::NORMALIZER::normalize($raw))->toBeNull(var_export($raw, true));
        }
    });

    it('test_format_groups — format puts dashes after every four symbols', function (): void {
        expect(CodesTestHelpers::GENERATOR::format('0123456789abcdefghjkmnpqrs'))->toBe('0123-4567-89ab-cdef-ghjk-mnpq-rs');
    });

    it('test_hash_code — the hash of a code is the sha256 of its normalized form', function (): void {
        $hashOf = CodesTestHelpers::NORMALIZER;
        $hash = $hashOf::hashCode(str_repeat('0', 26));

        $zeros = $hashOf::normalize('0000-0000-0000-0000-0000-0000-00');
        Assert::assertIsString($zeros, 'normalize() did not return a string');

        expect($hash)->toMatch('/^[0-9a-f]{64}$/')
            ->and($hash)->toBe($hashOf::hashCode($zeros))
            ->and($hash)->not->toBe($hashOf::hashCode('1'.str_repeat('0', 25)));
    });
});
