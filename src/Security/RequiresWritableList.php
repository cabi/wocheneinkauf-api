<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Marks an action that changes the list of the X-Wocheneinkauf-List header
 * (Python's `writable_list`). ListContextResolver stores that list in the
 * `writable_list` request attribute, so an argument named `$writable_list` of
 * type ListRow receives it.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class RequiresWritableList
{
}
