<?php
declare(strict_types=1);

namespace App\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Warns when PHP is reached from a private address although no proxy is
 * trusted: the rate limit then counts the proxy, not the visitor.
 *
 * The warning is logged once per PHP process, and not in debug mode.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 999)]
final class ProxyHintListener
{
    private static bool $warned = false;

    public function __construct(
        private LoggerInterface $logger,
        private bool $debug,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->debug || self::$warned || Request::getTrustedProxies() !== []) {
            return;
        }

        $ip = $event->getRequest()->server->get('REMOTE_ADDR', '');

        // filter_var() answers false for an invalid address as well, which is no visitor either.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return;
        }

        self::$warned = true;
        $this->logger->warning(
            'TRUSTED_PROXIES is empty, but PHP was reached from the private address {ip}: unless PHP sees the clients directly, all visitors share one rate-limit bucket (docs/08-deployment.md, section 1)',
            ['ip' => $ip],
        );
    }
}
