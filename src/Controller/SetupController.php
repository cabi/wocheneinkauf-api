<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\ApiException;
use App\Http\ApiResponse;
use App\RateLimit\RateLimitService;
use App\Setup\MigrationFailed;
use App\Setup\MigrationService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /setup/migrate: runs the pending migrations, for a deployment without
 * shell access (docs/01-spec.md, "Portability"). The body is
 * {"token": "..."} with WOCHENEINKAUF_SETUP_TOKEN. An empty token switches
 * the endpoint off: it then does not exist.
 *
 * A wrong token counts in the `not_found` rate limit (`RateLimitService`), so
 * guesses at the token get `429` after WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE tries,
 * and every rejected request is logged as a warning, without the token or the address.
 *
 * The errors are thrown; ApiErrorListener answers them with the {"detail": ...}
 * body, and NoStoreListener marks the responses of the section no-store.
 */
final readonly class SetupController
{
    public function __construct(
        private MigrationService $migrations,
        #[Autowire('%wocheneinkauf.setup_token%')]
        private string $token,
        private RateLimitService $rates,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/setup/migrate', name: 'setup_migrate', methods: ['POST'])]
    public function migrate(Request $request): ApiResponse
    {
        if ('' === $this->token) {
            throw new NotFoundHttpException();
        }

        if (! $this->isAuthorized($request)) {
            // A wrong token counts in the not_found bucket, so guesses get 429 after the limit.
            $this->rates->hitNotFound($request);
            // No token and no address in the record: the log must not collect what was guessed.
            $this->logger->warning('setup: migration request with a wrong token');

            throw new ApiException(401, 'unauthorized');
        }

        try {
            $migrations = $this->migrations->run();
        } catch (MigrationFailed $failure) {
            $this->logger->error('Migration through the setup endpoint failed.', ['exception' => $failure]);

            throw new ApiException(500, 'migration failed');
        }

        return new ApiResponse(['ok' => true, 'migrations' => $migrations]);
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
}
