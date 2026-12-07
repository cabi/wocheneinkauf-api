<?php

declare(strict_types=1);

namespace App\Exception;

/** A photo was to be remembered without a caption or emoji for its label. */
final class LabelRequired extends ApiException
{
    public function __construct()
    {
        parent::__construct(400, 'text required to remember a photo');
    }
}
