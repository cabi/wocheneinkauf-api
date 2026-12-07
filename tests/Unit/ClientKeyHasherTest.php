<?php

declare(strict_types=1);

use App\RateLimit\ClientKeyHasher;

/*
 * Ports of the key tests of tests/test_ratelimit.py (wocheneinkauf-api-docker):
 *
 * - test_ip_key_v4_and_v6_prefix (test_ratelimit.py:80)
 * - test_ip_key_non_ip_passthrough (test_ratelimit.py:91)
 *
 * Python function `app.ratelimit.ip_key(host)` -> PHP `App\RateLimit\ClientKeyHasher`
 * (plan decision 5). These tests fix its constructor and method names:
 *
 * - new ClientKeyHasher(string $secret)
 * - ipKey(string $host) -> string   the port of ip_key
 * - key(string $host) -> string     sha256('wocheneinkauf-rate:' . secret . ipKey(host)),
 *                                   the key under which rate_buckets stores a client
 *
 * The bucket tests of the same file live in tests/Unit/RateLimiterTest.php.
 */

describe('test_ratelimit.py', function (): void {
    it('test_ip_key_v4_and_v6_prefix — an IPv4 address is its own key, an IPv6 address counts per /64', function (): void {
        $hasher = new ClientKeyHasher('secret');

        expect($hasher->ipKey('192.0.2.7'))->toBe('192.0.2.7');

        $a = $hasher->ipKey('2001:db8:1:2:aaaa::1');
        $b = $hasher->ipKey('2001:db8:1:2:ffff:ffff:ffff:ffff');
        $c = $hasher->ipKey('2001:db8:1:3::1');

        expect($a)->toBe('2001:db8:1:2::/64')
            ->and($b)->toBe('2001:db8:1:2::/64')
            ->and($c)->not->toBe($a)
            // IPv4-mapped IPv6 counts as the IPv4 address
            ->and($hasher->ipKey('::ffff:192.0.2.7'))->toBe('192.0.2.7');
    });

    it('test_ip_key_non_ip_passthrough — a host that is not an IP address is the key itself', function (): void {
        $hasher = new ClientKeyHasher('secret');

        // e.g. the TestClient host or a unix socket peer
        expect($hasher->ipKey('testclient'))->toBe('testclient')
            ->and($hasher->ipKey(''))->toBe('');
    });

    it('client key — the bucket key hashes the prefix, the secret and the client key', function (): void {
        $hasher = new ClientKeyHasher('secret');

        expect($hasher->key('192.0.2.7'))->toBe(hash('sha256', 'wocheneinkauf-rate:secret192.0.2.7'))
            ->and($hasher->key('2001:db8:1:2:aaaa::1'))->toBe(hash('sha256', 'wocheneinkauf-rate:secret2001:db8:1:2::/64'))
            ->and($hasher->key('testclient'))->toBe(hash('sha256', 'wocheneinkauf-rate:secrettestclient'));
    });
});
