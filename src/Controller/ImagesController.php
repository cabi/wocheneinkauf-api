<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\ApiException;
use App\Photo\ImageSize;
use App\Photo\PhotoStorage;
use App\Security\RequiresList;
use App\Store\ListRow;
use App\Store\Store;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The image route of app/main.py: get_image. */
final readonly class ImagesController
{
    public function __construct(
        private Store $store,
        private PhotoStorage $photos,
    ) {
    }

    /**
     * Serves an image of the list, or its thumbnail with size=thumb. A name the
     * list has no photo of is 404, as is a file that is missing on disk.
     */
    #[RequiresList]
    #[Route('/images/{name}', name: 'image_get', methods: ['GET'])]
    public function getImage(ListRow $current_list, Request $request, string $name, string $size = 'full'): Response
    {
        $wanted = ImageSize::tryFrom($size) ?? throw ApiException::invalidSize();

        $listId = $current_list->id;
        $hasThumb = $this->store->photoFile($listId, $name);
        if ($hasThumb === null) {
            throw ApiException::imageNotFound();
        }

        $path = $this->photos->imagePath($listId, $name);
        $thumb = $this->photos->thumbPath($listId, $name);
        if ($wanted === ImageSize::Thumb && $hasThumb && is_file($thumb)) {
            $path = $thumb;
        }
        if (!is_file($path)) {
            throw ApiException::imageNotFound();
        }

        return $this->photos->imageResponse($path, $request);
    }
}
