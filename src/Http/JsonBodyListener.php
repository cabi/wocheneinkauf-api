<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ValidationFailed;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Validates the path and query parameters of the action (RequestParameters)
 * and then its JSON body, in the order FastAPI resolves them: the
 * dependencies first (ListContextResolver answers 404 list_not_found), then
 * the path and query parameters, then the body.
 *
 * A parameter of a JsonBody subclass gets the decoded and validated object in
 * the request attribute of the parameter's name (the
 * RequestAttributeValueResolver passes it on). The failures are FastAPI's, as
 * the detail of a 422.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
final readonly class JsonBodyListener
{
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $action = ControllerAction::forRequest($request);
        if ($action === null) {
            return;
        }

        RequestParameters::validate($action, $request);

        $body = JsonBody::parameter($action);
        if ($body === null) {
            return;
        }

        [$name, $class] = $body;
        $request->attributes->set($name, $class::fromJson(self::decode($request)));
    }

    /**
     * The decoded body as the members of a JSON object. The members of a
     * nested object are arrays too, so that a nested model reads its fields
     * the same way (Python's nested models).
     *
     * @return array<string, mixed>
     *
     * @throws ValidationFailed
     */
    private static function decode(Request $request): array
    {
        $content = $request->getContent();
        if ($content === '') {
            throw new ValidationFailed('body: Field required');
        }

        // A body FastAPI does not read as JSON stays bytes, which is no dictionary to extract fields from.
        // Only an object decodes to a dictionary: an empty JSON array would look like an empty object.
        $json = JsonBody::isJson($request) && preg_match('/^\s*\{/', $content) === 1 ? json_decode($content, true, 64) : null;
        if (!\is_array($json)) {
            throw new ValidationFailed('body: Input should be a valid dictionary or object to extract fields from');
        }

        /** @var array<string, mixed> */
        return $json;
    }
}
