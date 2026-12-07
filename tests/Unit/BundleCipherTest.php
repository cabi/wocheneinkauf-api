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
 * Python fixtures: the "python fixture" tests pin seal(), tokenHash() and
 * unseal() to the bytes that `app.bundles` of wocheneinkauf-api-docker
 * (Python 3.14) produces. Each payload and token hash is the output of
 * `python3 -c "import app.bundles as b; print(b.seal(token, codes).hex()); print(b.token_hash(token))"`:
 *
 * - python fixture — seal() reproduces the Python payload byte for byte
 * - python fixture — unseal() opens the Python payload, and rejects grouped codes like Python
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

    it('python fixture — seal() reproduces the Python payload byte for byte', function (): void {
        // [token, codes, token_hash(token), seal(token, codes).hex()]
        $fixtures = [
            ['aaaa-bbbb-cccc-dddd-eeee-ff', ['aaaa-bbbb-cccc-dddd-eeee-ff', 'zzzz-zzzz-zzzz-zzzz-zzzz-zz'], 'a6c9b4605d3dc1a568d9df2ea2a5063ce57b3e22b972fcf2d09d7ad785a760c4', 'a0dea39e8ec72bbfcb4adfe9c364abcd40c74e495b3a1f655695a74a14aa3128a205c094be8e8363d1f9f38d9d121fef253dd8365badae39beb38805ad'],
            ['2307-kmg6-pq5r-7zzz-7zzz-7z', ['7kq2m9xd1c4b6g8h0j2k4m6npq', 'zzzzzzzzzzzzzzzzzzzzzzzzzz'], '3224d4a2dac4f5c5fa7c48ce848b2428feff0f4c74ec806a54e62d16078aabe0', 'd73358d385481655d7548b35381ba4031783a192ee5be93dd0f1609bd80def69860251dc50dfe44222b53b90a954d9c3dbe6847ef353cc658c670a'],
        ];

        foreach ($fixtures as [$token, $codes, $tokenHash, $payload]) {
            expect(BundleCipherTestHelpers::hex(BundleCipherTestHelpers::CIPHER::seal($token, $codes)))->toBe($payload, $token)
                ->and(BundleCipherTestHelpers::CIPHER::tokenHash($token))->toBe($tokenHash, $token);
        }
    });

    it('python fixture — unseal() opens the Python payload, and rejects grouped codes like Python', function (): void {
        $payload = hex2bin('d73358d385481655d7548b35381ba4031783a192ee5be93dd0f1609bd80def69860251dc50dfe44222b53b90a954d9c3dbe6847ef353cc658c670a');
        Assert::assertNotFalse($payload);

        expect(BundleCipherTestHelpers::CIPHER::unseal('2307-kmg6-pq5r-7zzz-7zzz-7z', $payload))
            ->toBe(['7kq2m9xd1c4b6g8h0j2k4m6npq', 'zzzzzzzzzzzzzzzzzzzzzzzzzz']);

        // The codes of the first fixture are in grouped form, which unseal() rejects as Python's unseal() does.
        $grouped = hex2bin('a0dea39e8ec72bbfcb4adfe9c364abcd40c74e495b3a1f655695a74a14aa3128a205c094be8e8363d1f9f38d9d121fef253dd8365badae39beb38805ad');
        Assert::assertNotFalse($grouped);

        expect(static fn (): array => BundleCipherTestHelpers::CIPHER::unseal('aaaa-bbbb-cccc-dddd-eeee-ff', $grouped))
            ->toThrow(ValueError::class);
    });
});
