<?php

declare(strict_types=1);

namespace App\Exception;

/** A unique key was taken meanwhile: a list code or an item text (Python's Conflict). */
final class Conflict extends ApiException
{
    public function __construct()
    {
        parent::__construct(409, 'item already exists');
    }
}
