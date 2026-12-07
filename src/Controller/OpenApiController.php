<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Yaml\Yaml;

/**
 * GET /docs.json: the OpenAPI document of docs/02-openapi.yaml as JSON. Only
 * config/routes/dev/docs.yaml routes here, so the document is served in the
 * dev environment only (docs/01-spec.md, "Portability").
 */
#[AsController]
final readonly class OpenApiController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        $document = Yaml::parseFile($this->projectDir.'/docs/02-openapi.yaml');
        if (! \is_array($document)) {
            throw new \UnexpectedValueException('docs/02-openapi.yaml must hold a mapping.');
        }

        $response = new JsonResponse($document);
        $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $response;
    }
}
