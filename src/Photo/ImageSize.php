<?php

declare(strict_types=1);

namespace App\Photo;

/**
 * The sizes a photo is served in, the `size` query parameter of
 * GET /images/{name}: the stored image or its thumbnail.
 */
enum ImageSize: string
{
    case Full = 'full';
    case Thumb = 'thumb';
}
