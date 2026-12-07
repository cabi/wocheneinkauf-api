<?php

declare(strict_types=1);

namespace App\RateLimit;

/**
 * The rate-limit key of a client (port of Python's app.ratelimit.ip_key) and
 * the salted hash under which a client's buckets are stored, so that no IP
 * address is written to the database.
 */
final readonly class ClientKeyHasher
{
    private const PREFIX = 'wocheneinkauf-rate:';

    private const IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public function __construct(
        private string $secret,
    ) {
    }

    /**
     * IPv4 addresses count as themselves, IPv6 addresses per /64, because one
     * IPv6 host usually owns a whole /64. An IPv4-mapped IPv6 address counts as
     * the IPv4 address. A host that is not an IP address (the test client, a
     * unix socket peer) is the key itself.
     */
    public function ipKey(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return $host;
        }

        $packed = inet_pton($host);
        \assert($packed !== false);

        if (\strlen($packed) === 4) {
            return $host;
        }

        $prefix = substr($packed, 0, 12);
        if ($prefix === self::IPV4_MAPPED_PREFIX) {
            return self::text(substr($packed, 12));
        }

        return self::text(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /** The key of a client's bucket: sha256 of the prefix, the secret and the IP key. */
    public function key(string $host): string
    {
        return hash('sha256', self::PREFIX.$this->secret.$this->ipKey($host));
    }

    /** The text form of an address packed by inet_pton(), which inet_ntop() always accepts. */
    private static function text(string $packed): string
    {
        $text = inet_ntop($packed);
        \assert($text !== false);

        return $text;
    }
}
