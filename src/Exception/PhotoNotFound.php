<?php

declare(strict_types=1);

namespace App\Exception;

/** The photo does not exist (Python's NotFound("photo")). */
final class PhotoNotFound extends ApiException
{
    public function __construct()
    {
        parent::__construct(404, 'photo not found');
    }
}
