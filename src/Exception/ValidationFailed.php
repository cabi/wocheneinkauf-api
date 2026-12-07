<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * A request body or query failed validation (plan decision 3).
 *
 * The detail is the FastAPI text "<location>: <message>", such as
 * "body.name: Field required".
 */
final class ValidationFailed extends ApiException
{
    public function __construct(string $detail)
    {
        parent::__construct(422, $detail);
    }
}
