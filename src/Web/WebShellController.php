<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\Settings;
use App\Http\CacheControlBag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the built web client (app/webclient.py): the shell, its assets and
 * the fallback page while the build is missing. The routes live outside
 * src/Controller/ and are imported under the API prefix (config/routes.yaml),
 * so the shell moves with the API.
 */
final readonly class WebShellController
{

    private const POLL_PLACEHOLDER = '__WOCHENEINKAUF_POLL_SECONDS__';
    private const NOT_BUILT = '<h1>Wocheneinkauf</h1><p>Webclient nicht gebaut / Web client not built. Run npm ci and npm run build in web/.</p>';
    private const HASHED_ASSET = '{/[^/]+-[\w-]{8,}\.}';

    public function __construct(
        private Settings $settings,
        #[Autowire('%wocheneinkauf.web_dir%')]
        private string $webDir,
    ) {
    }

    #[Route('/', name: WebRoutes::SHELL, methods: ['GET'])]
    public function shell(): Response
    {
        $index = $this->webDir.'/index.html';
        $html = \is_file($index) ? \file_get_contents($index) : false;

        if ($html === false) {
            return $this->html(self::NOT_BUILT, 503);
        }

        return $this->html(str_replace(self::POLL_PLACEHOLDER, (string) $this->settings->longPollSeconds, $html), 200);
    }

    #[Route('/{resource}', name: WebRoutes::ASSET, methods: ['GET'], requirements: ['resource' => '.+'])]
    public function asset(string $resource): BinaryFileResponse
    {
        $root = realpath($this->webDir);
        $file = realpath($this->webDir.'/'.$resource);

        if ($root === false || $file === false || ! is_file($file) || ! str_starts_with($file, $root.\DIRECTORY_SEPARATOR)
            || str_starts_with($resource, '.') || $resource === 'index.html') {
            throw new NotFoundHttpException('Not Found');
        }

        // The type follows the file name, as Python's mimetypes module does for
        // StaticFiles; libmagic alone classifies minified CSS as plain text,
        // which browsers refuse together with nosniff. An unknown extension is
        // plain text there too, and text types carry the charset.
        $extension = \strtolower(\pathinfo($file, PATHINFO_EXTENSION));
        $contentType = MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'text/plain';
        if (\str_starts_with($contentType, 'text/')) {
            $contentType .= '; charset=utf-8';
        }
        $response = new BinaryFileResponse($file, 200, ['Content-Type' => $contentType], public: false);
        // Vite names built files with an 8 character hash: they never change.
        $cacheControl = preg_match(self::HASHED_ASSET, '/'.$resource) === 1
            ? 'public, max-age=31536000, immutable'
            : 'no-cache';
        CacheControlBag::setCacheControl($response, $cacheControl);

        return $response;
    }

    private function html(string $html, int $status): Response
    {
        $response = new Response($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
        CacheControlBag::setCacheControl($response, 'no-cache');

        return $response;
    }
}
