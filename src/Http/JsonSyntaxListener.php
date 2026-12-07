<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ValidationFailed;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Checks the JSON syntax of the body of an action that has a parameter of a
 * JsonBody subclass. A body that is not valid JSON fails with 422 and the
 * detail "body: JSON decode error", as in FastAPI.
 *
 * Runs before ListContextResolver: FastAPI reads the body before it resolves
 * the dependencies, so a malformed body is reported even when the list header
 * is missing or unknown. The fields of the body are validated later, by
 * JsonBodyListener.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 9)]
final readonly class JsonSyntaxListener
{
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $action = ControllerAction::forRequest($request);
        if ($action === null || JsonBody::parameter($action) === null) {
            return;
        }

        $content = $request->getContent();
        if ($content === '' || !JsonBody::isJson($request)) {
            return;
        }

        try {
            json_decode($content, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ValidationFailed('body: JSON decode error');
        }
    }
}
