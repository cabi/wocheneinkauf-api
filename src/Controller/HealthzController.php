<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\ApiResponse;
use Symfony\Component\Routing\Attribute\Route;

/** GET /healthz: the process answers (app/main.py healthz). */
final readonly class HealthzController
{
    #[Route('/healthz', name: 'healthz', methods: ['GET'])]
    public function healthz(): ApiResponse
    {
        return new ApiResponse(['ok' => true]);
    }
}
