<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/*
 * Ports of the cipher tests of tests/test_bundles.py (wocheneinkauf-api-docker):
 *
 * - test_token_is_normalized_crockford (test_bundles.py:18)
 * - test_seal_roundtrip_and_hides_codes (test_bundles.py:23)
 * - test_unseal_with_wrong_token_fails (test_bundles.py:33)
 * - test_hash_and_key_are_separated (test_bundles.py:39)
 *
 * The store and HTTP tests of the same file are in tests/Api/BundlesTest.php.
 *
 * Python module `app.bundles` (functions) -> `App\Bundle\BundleCipher` with static methods:
 *
 * - generate(): string, a normalized list code
 * - tokenHash(string $token): string, sha256 hex
 * - seal(string $token, array $listCodes): string, the payload bytes
 * - unseal(string $token, string $payload): array, throws ValueError on a bad payload
 * - private key(string $token): string, the raw key (`bundles._key`)
 *
 * The classes do not exist yet. BundleCipherTestHelpers holds their names as
 * strings, so PHPStan passes and the tests fail with "Class ... not found".
 */

final class BundleCipherTestHelpers
{
    public const CIPHER = 'App\Bundle\BundleCipher';
    public const GENERATOR = 'App\Codes\CodeGenerator';
    public const NORMALIZER = 'App\Codes\CodeNormalizer';

    /** `norm()` of test_bundles.py: a generated code in normalized form. */
    public static function norm(): string
    {
        $normalized = self::NORMALIZER::normalize(self::GENERATOR::generate());
        Assert::assertIsString($normalized, 'normalize() did not return a string');

        return $normalized;
    }

    /** The private cipher key of a token, as raw bytes (`bundles._key`). */
    public static function key(mixed $token): mixed
    {
        Assert::assertIsString($token, 'generate() did not return a string');

        return (new ReflectionMethod(self::CIPHER, 'key'))->invoke(null, $token);
    }

    /** The hex form of a payload (`payload.hex()`). */
    public static function hex(mixed $payload): string
    {
        Assert::assertIsString($payload, 'seal() did not return a string');

        return bin2hex($payload);
    }
}

describe('test_bundles.py', function (): void {
    it('test_token_is_normalized_crockford — a bundle token is a normalized list code', function (): void {
        $token = BundleCipherTestHelpers::CIPHER::generate();

        expect(BundleCipherTestHelpers::NORMALIZER::normalize($token))->toBe($token);
    });

    it('test_seal_roundtrip_and_hides_codes — a sealed bundle opens with its token and hides codes and token', function (): void {
        $token = BundleCipherTestHelpers::CIPHER::generate();
        $listCodes = [BundleCipherTestHelpers::norm(), BundleCipherTestHelpers::norm()];
        $payload = BundleCipherTestHelpers::CIPHER::seal($token, $listCodes);

        expect(BundleCipherTestHelpers::CIPHER::unseal($token, $payload))->toBe($listCodes);

        foreach ($listCodes as $code) {
            expect($payload)->not->toContain($code);
        }

        expect($payload)->not->toContain($token)
            ->and(BundleCipherTestHelpers::hex($payload))->not->toContain(BundleCipherTestHelpers::CIPHER::tokenHash($token));
    });

    it('test_unseal_with_wrong_token_fails — a payload sealed with another token does not open', function (): void {
        $payload = BundleCipherTestHelpers::CIPHER::seal(
            BundleCipherTestHelpers::CIPHER::generate(),
            [BundleCipherTestHelpers::norm(), BundleCipherTestHelpers::norm()],
        );

        expect(static fn (): mixed => BundleCipherTestHelpers::CIPHER::unseal(BundleCipherTestHelpers::CIPHER::generate(), $payload))
            ->toThrow(ValueError::class);
    });

    it('test_hash_and_key_are_separated — the stored token hash is not the cipher key', function (): void {
        $token = BundleCipherTestHelpers::CIPHER::generate();

        expect(BundleCipherTestHelpers::CIPHER::tokenHash($token))->not->toBe(BundleCipherTestHelpers::hex(BundleCipherTestHelpers::key($token)));
    });
});
