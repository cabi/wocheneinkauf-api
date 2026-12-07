<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\CacheControlBag;
use App\Setup\MigrationFailed;
use App\Setup\MigrationService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /setup/migrate: runs the pending migrations, for a deployment without
 * shell access (docs/01-spec.md, "Portability"). The body is
 * {"token": "..."} with WOCHENEINKAUF_SETUP_TOKEN. An empty token switches
 * the endpoint off: it then does not exist.
 */
final readonly class SetupController
{
    public function __construct(
        private MigrationService $migrations,
        #[Autowire('%wocheneinkauf.setup_token%')]
        private string $token,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/setup/migrate', name: 'setup_migrate', methods: ['POST'])]
    public function migrate(Request $request): JsonResponse
    {
        if ('' === $this->token) {
            return $this->response(404, ['detail' => 'Not Found']);
        }

        if (! $this->isAuthorized($request)) {
            return $this->response(401, ['detail' => 'unauthorized']);
        }

        try {
            $migrations = $this->migrations->run();
        } catch (MigrationFailed $failure) {
            $this->logger->error('Migration through the setup endpoint failed.', ['exception' => $failure]);

            return $this->response(500, ['detail' => 'migration failed']);
        }

        return $this->response(200, ['ok' => true, 'migrations' => $migrations]);
    }

    /** A missing, malformed or wrong token is not authorized. */
    private function isAuthorized(Request $request): bool
    {
        try {
            $token = $request->getPayload()->get('token');
        } catch (JsonException|BadRequestException) {
            return false;
        }

        return \is_string($token) && hash_equals($this->token, $token);
    }

    /** @param array<string, mixed> $body */
    private function response(int $status, array $body): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        CacheControlBag::setCacheControl($response, 'no-store');

        return $response;
    }
}
