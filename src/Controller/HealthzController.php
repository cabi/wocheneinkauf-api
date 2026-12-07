<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\ApiResponse;
use App\Http\CacheControlBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /healthz: the process answers (app/main.py healthz).
 *
 * PHP only: a document root other than public/ answers 503, so that the
 * health check of a deployment fails while the server reaches the application
 * through a wrong document root: the site does not work then, or the server
 * delivers files outside public/ that are not meant for the public.
 */
final readonly class HealthzController
{
    #[Route('/healthz', name: 'healthz', methods: ['GET'])]
    public function healthz(Request $request): ApiResponse
    {
        $documentRoot = $request->server->getString('DOCUMENT_ROOT');
        // realpath() on both sides: the server may name the directory through a symlink.
        if ($documentRoot !== '' && realpath($documentRoot) !== realpath(dirname(__DIR__, 2).'/public')) {
            $response = new ApiResponse(['detail' => 'document root must be public/'], 503);
            CacheControlBag::setCacheControl($response, 'no-store');

            return $response;
        }

        return new ApiResponse(['ok' => true]);
    }
}
