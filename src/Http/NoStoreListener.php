<?php

declare(strict_types=1);

namespace App\Http;

use App\Config\Settings;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Marks the responses that carry data of one list as private, so that no cache
 * stores them (app/main.py, middleware private_cache): every response under
 * the list, item, photo and event sections and every response to a request
 * that names a list in the X-Wocheneinkauf-List header. The bundle sections
 * follow the same rule in PHP only.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: 8)]
final readonly class NoStoreListener
{
    /**
     * Path sections after the API prefix. "setup" has no Python counterpart: the
     * migration result and the errors of the setup route are not cacheable either.
     * "bundles" and "bundle": the Python API sends no Cache-Control
     * there, and a bundle token reads the lists without the list header, so a
     * stored answer would be a stored copy of private data.
     */
    private const PRIVATE_SECTIONS = ['lists', 'list', 'items', 'photos', 'images', 'events', 'bundles', 'bundle', 'setup'];

    public function __construct(
        private Settings $settings,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if ($this->isPrivate($event->getRequest())) {
            CacheControlBag::setCacheControl($event->getResponse(), 'no-store');
        }
    }

    private function isPrivate(Request $request): bool
    {
        if ($request->headers->has('X-Wocheneinkauf-List')) {
            return true;
        }

        // The Python middleware reads the decoded path (request.url.path), e.g. /items%2F1 is /items/1.
        $path = rawurldecode($request->getPathInfo());
        $prefix = $this->settings->apiPrefix;
        if ($prefix !== '' && str_starts_with($path, $prefix)) {
            $path = substr($path, \strlen($prefix));
        }

        $section = explode('/', ltrim($path, '/'))[0];

        return \in_array($section, self::PRIVATE_SECTIONS, true);
    }
}
