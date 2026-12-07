<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * A JSON response encoded the way FastAPI encodes its JSONResponse
 * (app/main.py): UTF-8 stays as it is and slashes are not escaped.
 */
final class ApiResponse extends JsonResponse
{
    public const ENCODING_OPTIONS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    protected int $encodingOptions = self::ENCODING_OPTIONS;

    public function prepare(Request $request): static
    {
        // uvicorn sends the length of every body; the web server in front of PHP sends none.
        $this->headers->set('Content-Length', (string) \strlen((string) $this->getContent()));

        return parent::prepare($request);
    }
}
