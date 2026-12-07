<?php

declare(strict_types=1);

namespace App\Exception;

/** The item does not exist in the list (Python's NotFound("item")). */
final class ItemNotFound extends ApiException
{
    public function __construct()
    {
        parent::__construct(404, 'item not found');
    }
}
