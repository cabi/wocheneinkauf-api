<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Removes the headers Symfony adds to a response on its own, because the
 * Python API sends none of them:
 *
 * - Cache-Control: ResponseHeaderBag computes "no-cache, private" for every
 *   response that gets no explicit value. FastAPI sends the header only where
 *   a route or the middleware of app/webclient.py sets it. An explicit value
 *   (CacheControlBag::setCacheControl()) is left alone.
 * - Content-Type: Response::prepare() adds "text/html; charset=UTF-8" to an
 *   empty body, such as the redirect from the bare API prefix, and PHP itself
 *   sends that header when a script sends none (as Response::prepare() does for
 *   204 and 304, the default mime type is switched off for the response).
 *
 * Runs after ResponseListener, which prepares the response.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -1)]
final readonly class FrameworkDefaultsListener
{
    /**
     * The values ResponseHeaderBag::computeCacheControlValue() makes up for a
     * response without an explicit value: the keys of
     * ResponseHeaderBag::DEFAULT_CACHE_CONTROL of symfony/http-foundation 8.2.
     * CacheControlBag writes explicit values into the same header bag; read
     * both classes again on every upgrade of that package.
     */
    private const COMPUTED_CACHE_CONTROL = ['no-cache, private', 'private, must-revalidate'];

    public function __invoke(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $headers = $response->headers;

        if (\in_array($headers->get('Cache-Control'), self::COMPUTED_CACHE_CONTROL, true)) {
            $headers->remove('Cache-Control');
        }

        if ('' !== $response->getContent()) {
            return;
        }

        if ('text/html; charset='.$response->getCharset() === $headers->get('Content-Type')) {
            $headers->remove('Content-Type');
        }

        if (! $headers->has('Content-Type')) {
            ini_set('default_mimetype', '');
        }
    }
}
