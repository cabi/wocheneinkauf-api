<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\SchemaOutdated;
use App\Schema\SchemaStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses API requests with 503 {"detail": "schema_outdated"} while a
 * migration is pending (docs/01-spec.md, "Portability"). The web shell and
 * the migration endpoint stay available, so that the application can be
 * brought up to date. Runs right after the router, before anything touches
 * the database.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 31)]
final readonly class SchemaGateListener
{
    /** The route that runs the migrations, so it must not be gated. */
    public const SETUP_ROUTE = 'setup_migrate';

    /** Request attribute where the gate leaves its answer (bool), for the listeners of kernel.terminate. */
    public const SCHEMA_CURRENT_ATTRIBUTE = '_schema_current';

    /** Routes of the web shell and its assets. */
    public const WEB_ROUTE_PREFIX = 'web_';

    public function __construct(
        private SchemaStatus $schema,
        #[Autowire('%wocheneinkauf.schema_gate%')]
        private bool $enabled,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        // Sub-requests are left alone: the error page of the dev environment
        // repeats the failed route to render it. Answered requests (the
        // redirect from the bare prefix) need no database.
        if (! $event->isMainRequest() || ! $this->enabled || $event->hasResponse()) {
            return;
        }

        $route = $event->getRequest()->attributes->getString('_route');

        if ($route === self::SETUP_ROUTE || str_starts_with($route, self::WEB_ROUTE_PREFIX)) {
            return;
        }

        $current = $this->schema->isCurrent();
        $event->getRequest()->attributes->set(self::SCHEMA_CURRENT_ATTRIBUTE, $current);

        if (! $current) {
            throw new SchemaOutdated();
        }
    }
}
