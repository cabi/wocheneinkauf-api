<?php

declare(strict_types=1);

namespace App\Store;

use App\Exception\ApiException;
use App\Exception\Conflict;

/**
 * Draws a new code or token until the store accepts its hash, as app/main.py
 * does in create_list and create_bundle: a hash that exists already is a
 * collision, and three collisions in a row end the request with a 500.
 */
final class CreateWithRetry
{
    /** Attempts per request, as in app/main.py. */
    public const ATTEMPTS = 3;

    /**
     * @template T
     *
     * @param \Closure(): T           $create
     * @param \Closure(): ApiException $gaveUp
     *
     * @return T
     */
    public static function onConflict(\Closure $create, \Closure $gaveUp): mixed
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            try {
                return $create();
            } catch (Conflict) {
                // The hash of the code or token exists already: the next attempt draws a new one.
            }
        }

        throw $gaveUp();
    }
}
