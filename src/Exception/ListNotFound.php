<?php

declare(strict_types=1);

namespace App\Exception;

/** The list does not exist (Python's NotFound("list")). */
final class ListNotFound extends ApiException
{
    public function __construct()
    {
        parent::__construct(404, 'list_not_found');
    }
}
