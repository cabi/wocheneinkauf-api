<?php

declare(strict_types=1);

namespace App\Exception;

/** A text item was given without text. */
final class EmptyText extends ApiException
{
    public function __construct()
    {
        parent::__construct(400, 'empty text');
    }
}
