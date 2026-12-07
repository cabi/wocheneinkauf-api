<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Marks an action that works on the list of the X-Wocheneinkauf-List header
 * (Python's `current_list`). ListContextResolver stores that list in the
 * `current_list` request attribute, so an argument named `$current_list` of
 * type ListRow receives it.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class RequiresList
{
}
