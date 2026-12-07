<?php

declare(strict_types=1);

namespace App\Http;

use App\Web\WebShellController;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the security headers of the web shell (app/webclient.py) to the
 * responses of the shell and its assets.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: 8)]
final readonly class SecurityHeadersListener
{
    private const CONTENT_SECURITY_POLICY = "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; connect-src 'self'; img-src 'self' blob: data:; manifest-src 'self'; worker-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function __invoke(ResponseEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');

        $response = $event->getResponse();

        // The page of a missing build (503, webclient.py:28) carries the headers too; FastAPI's
        // errors, such as the 405 of a HEAD request, carry none.
        $shellAnswers = WebShellController::SHELL_ROUTE === $route && ($response->isSuccessful() || 503 === $response->getStatusCode());

        // Only a served asset carries the headers. The 404 of a missing one is FastAPI's bare JSON error (webclient.py:56).
        $assetAnswers = WebShellController::ASSET_ROUTE === $route && $response->isSuccessful();

        if (! $shellAnswers && ! $assetAnswers) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Content-Type-Options', 'nosniff');
    }
}
