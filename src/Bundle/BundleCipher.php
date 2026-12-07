<?php

declare(strict_types=1);

namespace App\Bundle;

use App\Codes\CodeGenerator;
use App\Codes\CodeNormalizer;
use ValueError;

/**
 * Share bundles: several list codes behind one token.
 *
 * The token is a random list code. The server stores only a lookup hash of
 * the token and the codes encrypted with a key derived from the token, so the
 * database alone reveals neither the token nor any list. Codes exist in clear
 * only while a request runs, as with every list access.
 *
 * Encryption: a keystream from SHAKE-256 of the key, XORed with the JSON of
 * the codes. Every token is drawn once, so a keystream is never reused.
 *
 * Port of the Python module `app.bundles`.
 */
final class BundleCipher
{
    private const ID_PREFIX = 'wocheneinkauf-bundle-id:';
    private const KEY_PREFIX = 'wocheneinkauf-bundle-key:';

    /** A new random token in normalized form. */
    public static function generate(): string
    {
        // normalize() returns null only for an invalid code, which generate() never returns.
        $token = CodeNormalizer::normalize(CodeGenerator::generate());
        \assert($token !== null);

        return $token;
    }

    /** The lookup key the database stores for a normalized token: sha256 hex. */
    public static function tokenHash(string $token): string
    {
        return hash('sha256', self::ID_PREFIX.$token);
    }

    /**
     * The codes encrypted for the token, the bytes to store in the database.
     *
     * @param list<string> $listCodes
     */
    public static function seal(string $token, array $listCodes): string
    {
        return self::xorWithKeystream($token, json_encode($listCodes, JSON_THROW_ON_ERROR));
    }

    /**
     * The normalized codes of a payload.
     *
     * @throws ValueError When the payload does not hold the JSON of a list of normalized codes
     *
     * @return list<string>
     */
    public static function unseal(string $token, string $payload): array
    {
        // json_decode() returns null for everything it cannot decode, non-ASCII
        // bytes included, and a payload holding null is no list of codes either.
        $value = json_decode(self::xorWithKeystream($token, $payload));
        $isCodeList = is_array($value)
            && array_all($value, static fn (mixed $code): bool => is_string($code) && CodeNormalizer::normalize($code) === $code);

        if (! $isCodeList) {
            throw new ValueError('bundle payload');
        }

        /** @var list<string> $value */
        return $value;
    }

    /** The cipher key of a token, as raw bytes. */
    private static function key(string $token): string
    {
        return hash('sha256', self::KEY_PREFIX.$token, true);
    }

    /** Data XORed with the SHAKE-256 keystream of the token's key. */
    private static function xorWithKeystream(string $token, string $data): string
    {
        return $data ^ Shake256::digest(self::key($token), strlen($data));
    }
}
