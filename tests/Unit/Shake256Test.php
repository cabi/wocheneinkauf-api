<?php

declare(strict_types=1);

use App\Bundle\Shake256;

/*
 * Known-answer tests for Shake256, the SHAKE-256 implementation that seals
 * the bundles.
 *
 * Every expected digest is the output of two implementations outside this
 * repository, which agree on all vectors: Python's hashlib.shake_256 (3.14,
 * CPython's own Keccak, the implementation the existing bundles were sealed
 * with) and OpenSSL 4.1.1 (`openssl dgst -shake256 -xoflen <length>`).
 * Reproduce a vector with
 * `python3 -c "import hashlib; print(hashlib.shake_256(<input>).hexdigest(<length>))"`.
 * The 32- and 64-byte digests of the empty input are the published SHAKE-256
 * test vectors.
 */

describe('FIPS 202 SHAKE-256', function (): void {
    it('digests the empty input to the published 32-byte vector', function (): void {
        expect(bin2hex(Shake256::digest('', 32)))->toBe('46b9dd2b0ba88d13233b3feb743eeb243fcd52ea62b81b82b50c27646ed5762f');
    });

    it('digests the empty input to the published 64-byte vector, which extends the 32-byte one', function (): void {
        expect(bin2hex(Shake256::digest('', 64)))->toBe('46b9dd2b0ba88d13233b3feb743eeb243fcd52ea62b81b82b50c27646ed5762fd75dc4ddd8c0f200cb05019d67b592f6fc821c49479ab48640292eacb3b7c4be');
    });

    it('digests an input of two blocks to an output of two blocks', function (): void {
        // Every byte value once: 256 bytes, so one block of 136 bytes and the rest.
        $input = pack('C*', ...range(0, 255));

        expect(bin2hex(Shake256::digest($input, 200)))->toBe('336c8aa7f2b08bda6bd7402cd2ea89760b7728a8b31802b80524756361165366ff8159f2f4568a2bfa286db6387895629938c2868a6421c37f988455763a75e4b9259e0a939aaa68295119ccea72c9f0ca7d048aa70eeeb4534c6bd08ecc6163217c790f33b84a89623f8e5538b734967e9490a48b7d0658afb4565364e8b234dfe6a2bceb12ce2130eec00bf2113615a276819d7815f5891d07600275f4d8fbc87b056f44bc2b141ca5ed9e4cb6e9a7bf71f520971dca1c8da6140e2af31faef5502e84991a2d9e');
    });

    it('cuts an output length that is not a multiple of the block size, instead of padding it', function (): void {
        $input = pack('C*', ...range(0, 255));
        $digest = Shake256::digest($input, 143);

        expect(strlen($digest))->toBe(143)
            ->and(bin2hex($digest))->toBe('336c8aa7f2b08bda6bd7402cd2ea89760b7728a8b31802b80524756361165366ff8159f2f4568a2bfa286db6387895629938c2868a6421c37f988455763a75e4b9259e0a939aaa68295119ccea72c9f0ca7d048aa70eeeb4534c6bd08ecc6163217c790f33b84a89623f8e5538b734967e9490a48b7d0658afb4565364e8b234dfe6a2bceb12ce2130eec00bf21136')
            ->and($digest)->toBe(substr(Shake256::digest($input, 200), 0, 143));
    });

    it('pads an input that ends on a block boundary like one that does not', function (): void {
        expect(bin2hex(Shake256::digest(str_repeat('a', 135), 32)))->toBe('55b991ece1e567b6e7c2c714444dd201cd51f4f3832d08e1d26bebc63e07a3d7')
            ->and(bin2hex(Shake256::digest(str_repeat('a', 136), 32)))->toBe('8fcc5a08f0a1f6827c9cf64ee8d16e0443106359ca6c8efd230759256f44996a')
            ->and(bin2hex(Shake256::digest(str_repeat('a', 137), 32)))->toBe('a44e1a438dad6273d540be65ee26386c59588efb09139dc086385d2db0c25782');
    });
});
