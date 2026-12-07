<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Sets Cache-Control on a response without rewriting the value. The Python
 * source sends plain "no-store", "no-cache" and
 * "public, max-age=31536000, immutable", and the tests pin these strings.
 *
 * ResponseHeaderBag::set() would sort the directives and append ", private"
 * (ResponseHeaderBag::computeCacheControlValue()), so this method writes the
 * header storage of the bag directly. It relies on protected members of
 * symfony/http-foundation 8.2: $headers and $headerNames of HeaderBag,
 * $cacheControl of HeaderBag, $computedCacheControl of ResponseHeaderBag, and
 * on remove() of ResponseHeaderBag. Read ResponseHeaderBag::set(), remove()
 * and computeCacheControlValue() again on every upgrade of that package.
 *
 * A response without an explicit value gets the computed "no-cache, private"
 * instead. FrameworkDefaultsListener removes such a computed value after the
 * response is prepared, because FastAPI sends no Cache-Control unless a
 * route or the middleware of app/webclient.py sets it.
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
            // The two directive arrays that ResponseHeaderBag::set() keeps in step with the header.
            $this->cacheControl = $this->parseCacheControl($value);
            $this->computedCacheControl = $this->cacheControl;
        })->call($response->headers, $value);
    }
}
