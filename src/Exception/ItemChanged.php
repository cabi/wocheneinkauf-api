<?php

declare(strict_types=1);

namespace App\Exception;

/** The item changed since the client last saw it. */
final class ItemChanged extends ApiException
{
    public function __construct()
    {
        parent::__construct(409, 'item_changed');
    }
}
