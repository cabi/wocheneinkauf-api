<?php

declare(strict_types=1);

namespace App\Http;

use App\Config\Settings;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends Strict-Transport-Security on every secure answer while DEFAULT_URI is an
 * https address. The release build adds the redirect from plain HTTP to HTTPS for
 * the same setting (tools/build-release.php), and a browser that has seen this
 * header keeps to HTTPS for a year on its own.
 *
 * The header belongs on secure answers only (RFC 6797, section 7.2): browsers
 * ignore it over plain HTTP.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: 7)]
final readonly class HstsListener
{
    private const HEADER = 'max-age=31536000';

    public function __construct(
        private Settings $settings,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        // The same rule as tools/build-release.php: the scheme decides, the host does not.
        $isHttps = 'https' === parse_url($this->settings->defaultUri ?? '', PHP_URL_SCHEME);
        if (!$isHttps || !$event->getRequest()->isSecure()) {
            return;
        }

        $event->getResponse()->headers->set('Strict-Transport-Security', self::HEADER);
    }
}
