<?php

declare(strict_types=1);

namespace App\Exception;

/** No more photos can be remembered in the list. */
final class PhotoLimitReached extends ApiException
{
    public function __construct()
    {
        parent::__construct(409, 'photo_limit');
    }
}
