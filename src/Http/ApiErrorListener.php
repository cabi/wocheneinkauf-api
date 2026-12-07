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
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $event->setResponse($this->response($event->getThrowable()));
        $event->stopPropagation();
    }

    private function response(\Throwable $exception): JsonResponse
    {
        [$status, $detail] = match (true) {
            $exception instanceof ApiException => [$exception->status, $exception->detail],
            $exception instanceof HttpExceptionInterface => [$exception->getStatusCode(), $this->frameworkDetail($exception)],
            default => $this->internalError($exception),
        };

        return JsonResponse::fromJsonString(
            json_encode(['detail' => $detail], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $status,
            $this->headers($exception),
        );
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

    /** @return array<string, string> */
    private function headers(\Throwable $exception): array
    {
        if ($exception instanceof RateLimited) {
            return ['Retry-After' => (string) $exception->retryAfter];
        }
        if ($exception instanceof SchemaOutdated) {
            return ['Cache-Control' => 'no-store'];
        }

        return [];
    }
}
