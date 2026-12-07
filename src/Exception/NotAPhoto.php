<?php

declare(strict_types=1);

namespace App\Exception;

/** The remember flag was set on an item that is not a photo. */
final class NotAPhoto extends ApiException
{
    public function __construct()
    {
        parent::__construct(400, 'persist only applies to photo items');
    }
}
