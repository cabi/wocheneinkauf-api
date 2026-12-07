<?php

declare(strict_types=1);

namespace App\Bundle;

/**
 * SHAKE-256, the extendable-output function of FIPS 202.
 *
 * PHP's hash extension has no SHAKE and no stable Packagist package adds one,
 * so the Keccak sponge lives in the repository. Existing bundles are sealed
 * with a keystream from Python's hashlib.shake_256, so the output has to stay
 * byte-identical to it. Shake256Test pins this with known-answer vectors.
 *
 * The 25 lanes of the Keccak state, keyed by their index x + 5*y, form the type Lanes.
 *
 * @phpstan-type Lanes array<int, int>
 */
final class Shake256
{
    private function __construct()
    {
    }

    /** The block size of SHAKE-256 in bytes (FIPS 202: rate 1088 bits). */
    private const SHAKE_RATE = 136;

    /** The rotation of the ρ step per lane; lanes are indexed as x + 5*y. */
    private const ROTATION_OFFSETS = [
        0, 1, 62, 28, 27,
        36, 44, 6, 55, 20,
        3, 10, 43, 25, 39,
        41, 45, 15, 21, 8,
        18, 2, 61, 56, 14,
    ];

    /** The target lane of the π step per source lane. */
    private const PI_TARGETS = [
        0, 10, 20, 5, 15,
        16, 1, 11, 21, 6,
        7, 17, 2, 12, 22,
        23, 8, 18, 3, 13,
        14, 24, 9, 19, 4,
    ];

    /**
     * The round constants of the ι step. PHP integers are signed, so a
     * constant with the top bit set is PHP_INT_MIN plus its low 63 bits.
     */
    private const ROUND_CONSTANTS = [
        0x0000_0000_0000_0001, 0x0000_0000_0000_8082, \PHP_INT_MIN | 0x0000_0000_0000_808a, \PHP_INT_MIN | 0x0000_0000_8000_8000,
        0x0000_0000_0000_808b, 0x0000_0000_8000_0001, \PHP_INT_MIN | 0x0000_0000_8000_8081, \PHP_INT_MIN | 0x0000_0000_0000_8009,
        0x0000_0000_0000_008a, 0x0000_0000_0000_0088, 0x0000_0000_8000_8009, 0x0000_0000_8000_000a,
        0x0000_0000_8000_808b, \PHP_INT_MIN | 0x0000_0000_0000_008b, \PHP_INT_MIN | 0x0000_0000_0000_8089, \PHP_INT_MIN | 0x0000_0000_0000_8003,
        \PHP_INT_MIN | 0x0000_0000_0000_8002, \PHP_INT_MIN | 0x0000_0000_0000_0080, 0x0000_0000_0000_800a, \PHP_INT_MIN | 0x0000_0000_8000_000a,
        \PHP_INT_MIN | 0x0000_0000_8000_8081, \PHP_INT_MIN | 0x0000_0000_0000_8080, 0x0000_0000_8000_0001, \PHP_INT_MIN | 0x0000_0000_8000_8008,
    ];

    /**
     * The first length bytes of the SHAKE-256 digest of the input.
     *
     * @param int<0, max> $length
     */
    public static function digest(string $input, int $length): string
    {
        $state = self::absorb($input);
        $output = '';

        while (strlen($output) < $length) {
            $output .= substr(pack('P*', ...$state), 0, self::SHAKE_RATE);
            $state = self::keccakF1600($state);
        }

        return substr($output, 0, $length);
    }

    /**
     * The state after absorbing the input, block by block.
     *
     * @return Lanes
     */
    private static function absorb(string $input): array
    {
        $state = array_fill(0, 25, 0);

        foreach (str_split(self::pad($input), self::SHAKE_RATE) as $block) {
            $unpacked = unpack('P*', $block);
            \assert($unpacked !== false);

            /** @var list<int> $lanes */
            $lanes = array_values($unpacked);

            foreach ($lanes as $i => $lane) {
                $state[$i] ^= $lane;
            }

            $state = self::keccakF1600($state);
        }

        return $state;
    }

    /**
     * The input followed by the SHAKE padding of FIPS 202: 0x1f, zeros, and
     * the bit 0x80 in the last byte of the block. Both share a byte (0x9f)
     * when 0x1f lands on the last byte.
     */
    private static function pad(string $input): string
    {
        $padded = $input."\x1f";
        $zeros = (self::SHAKE_RATE - strlen($padded) % self::SHAKE_RATE) % self::SHAKE_RATE;
        $padded .= str_repeat("\0", $zeros);
        $last = strlen($padded) - 1;
        $padded[$last] = chr(ord($padded[$last]) | 0x80);

        return $padded;
    }

    /**
     * The Keccak-f[1600] permutation: 24 rounds of θ, ρ, π, χ and ι.
     *
     * @param Lanes $state
     * @return Lanes
     */
    private static function keccakF1600(array $state): array
    {
        for ($round = 0; $round < 24; $round++) {
            $state = self::theta($state);
            $state = self::rhoPi($state);
            $state = self::chi($state);
            $state[0] ^= self::ROUND_CONSTANTS[$round];
        }

        return $state;
    }

    /**
     * θ: every lane of a column takes the parity of the two neighbouring columns.
     *
     * @param Lanes $state
     * @return Lanes
     */
    private static function theta(array $state): array
    {
        $parity = [];

        for ($x = 0; $x < 5; $x++) {
            $parity[$x] = $state[$x] ^ $state[$x + 5] ^ $state[$x + 10] ^ $state[$x + 15] ^ $state[$x + 20];
        }

        for ($x = 0; $x < 5; $x++) {
            $d = $parity[($x + 4) % 5] ^ self::rotl($parity[($x + 1) % 5], 1);

            for ($y = 0; $y < 5; $y++) {
                $state[$x + 5 * $y] ^= $d;
            }
        }

        return $state;
    }

    /**
     * ρ and π: every lane rotates by its offset and moves to its target lane.
     *
     * @param Lanes $state
     * @return Lanes
     */
    private static function rhoPi(array $state): array
    {
        // Pre-filled, so the lanes keep their index order, which pack() relies on.
        $moved = array_fill(0, 25, 0);

        for ($i = 0; $i < 25; $i++) {
            $moved[self::PI_TARGETS[$i]] = self::rotl($state[$i], self::ROTATION_OFFSETS[$i]);
        }

        return $moved;
    }

    /**
     * χ: every lane takes the AND of the next two lanes of its row.
     *
     * @param Lanes $state
     * @return Lanes
     */
    private static function chi(array $state): array
    {
        $old = $state;

        for ($y = 0; $y < 5; $y++) {
            for ($x = 0; $x < 5; $x++) {
                $row = 5 * $y;
                $state[$row + $x] = $old[$row + $x] ^ (~$old[$row + ($x + 1) % 5] & $old[$row + ($x + 2) % 5]);
            }
        }

        return $state;
    }

    /**
     * A 64-bit lane rotated left. The right shift copies the sign bit, so the
     * bits that leave at the top are masked back in at the bottom.
     */
    private static function rotl(int $lane, int $shift): int
    {
        return ($lane << $shift) | (($lane >> (64 - $shift)) & (\PHP_INT_MAX >> (63 - $shift)));
    }
}
