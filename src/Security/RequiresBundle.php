<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Marks an action that reads the bundle of the X-Wocheneinkauf-Bundle header.
 * ListContextResolver puts the bundle's lists in the `bundle` request
 * attribute, so an argument named `$bundle` receives them.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class RequiresBundle
{
}
