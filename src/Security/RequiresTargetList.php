<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Marks an action that moves an item to the list of the
 * X-Wocheneinkauf-Target-List header (Python's `target_list`). The action also
 * carries RequiresWritableList for the source list: the source is resolved
 * first. ListContextResolver stores the target in the `target_list` request
 * attribute, so an argument named `$target_list` of type ListRow receives it.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class RequiresTargetList
{
}
