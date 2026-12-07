<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Sets Cache-Control on a response without rewriting the value. The Python
 * source sends plain "no-store", "no-cache" and
 * "public, max-age=31536000, immutable", and the tests pin these strings.
 * ResponseHeaderBag::set() would otherwise sort the directives and append
 * ", private" (see ResponseHeaderBag::computeCacheControlValue()).
 */
final class CacheControlBag extends ResponseHeaderBag
{
    public static function setCacheControl(Response $response, string $value): void
    {
        // The header storage of the bag is protected, and replacing the bag of
        // a response is deprecated, so the write happens in the scope of this
        // class on the bag that the response already owns.
        (function (string $value): void {
            $this->remove('Cache-Control');
            $this->headers['cache-control'] = [$value];
            $this->headerNames['cache-control'] = 'Cache-Control';
            $this->computedCacheControl['cache-control'] = $this->cacheControl = $this->parseCacheControl($value);
        })->call($response->headers, $value);
    }
}
