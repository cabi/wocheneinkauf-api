<?php

declare(strict_types=1);

namespace App\Exception;

/** The photo already has a thumbnail (Python's Conflict("thumb")). */
final class ThumbnailExists extends ApiException
{
    public function __construct()
    {
        parent::__construct(409, 'thumbnail exists');
    }
}
