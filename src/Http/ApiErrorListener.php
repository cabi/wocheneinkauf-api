<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ApiException;
use App\Exception\RateLimited;
use App\Exception\SchemaOutdated;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns every uncaught exception into FastAPI's error body {"detail": ...} (plan decision 3).
 *
 * Port of the exception handlers of app/main.py. An exception the API does not know
 * becomes "Internal Server Error": the body never shows a stack trace.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 100)]
final readonly class ApiErrorListener
{
    public function __construct(
        private LoggerInterface $logger,
        private MatchingRoute $routes,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $response = $this->response($exception);

        if ($exception instanceof MethodNotAllowedHttpException) {
            // FastAPI names the methods of the first route the path fits; the router's Allow header merges every route's methods.
            $methods = $this->routes->first($event->getRequest()->getPathInfo())?->getMethods() ?? [];
            if ($methods !== []) {
                $response->headers->set('Allow', strtoupper(implode(', ', $methods)));
            }
        }

        if ($event->getRequest()->isMethod('HEAD')) {
            // The body of a HEAD response is dropped (Response::prepare()); its length is sent anyway, as Starlette does.
            $response->headers->set('Content-Length', (string) \strlen((string) $response->getContent()));
        }

        $event->setResponse($response);
        $event->stopPropagation();
    }

    private function response(\Throwable $exception): JsonResponse
    {
        [$status, $detail] = match (true) {
            $exception instanceof ApiException => [$exception->status, $exception->detail],
            $exception instanceof HttpExceptionInterface => [$exception->getStatusCode(), $this->frameworkDetail($exception)],
            default => $this->internalError($exception),
        };

        $response = JsonResponse::fromJsonString(
            json_encode(['detail' => $detail], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $status,
            $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [],
        );

        if ($exception instanceof SchemaOutdated) {
            // The plain "no-store" of healthz in app/main.py; ResponseHeaderBag would make it "no-store, private".
            CacheControlBag::setCacheControl($response, 'no-store');
        }

        if ($exception instanceof RateLimited) {
            $response->headers->set('Retry-After', (string) $exception->retryAfter);
        }

        return $response;
    }

    /** FastAPI's own texts for the two errors the framework raises without a message of its own. */
    private function frameworkDetail(HttpExceptionInterface $exception): string
    {
        return match ($exception->getStatusCode()) {
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            default => $exception->getMessage(),
        };
    }

    /** Logs the unknown error and answers a body without a stack trace. */
    /**
     * Logs the unknown error and answers a body without a stack trace.
     *
     * @return array{int, string}
     */
    private function internalError(\Throwable $exception): array
    {
        $this->logger->error($exception->getMessage(), ['exception' => $exception]);

        return [500, 'Internal Server Error'];
    }

}
