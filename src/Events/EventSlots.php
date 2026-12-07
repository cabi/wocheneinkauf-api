<?php

declare(strict_types=1);

namespace App\Events;

use App\Config\Settings;
use Doctrine\DBAL\Connection;

/**
 * Caps the long polls of /events that wait at once, with MariaDB named locks.
 *
 * Python needs no cap: one event loop serves every request. A PHP-FPM worker
 * waits in one long poll, so pm.max_children open polls hold every worker and
 * the whole API stalls. A poll takes one of the
 * WOCHENEINKAUF_EVENTS_PER_LIST slots of its list and one of the
 * WOCHENEINKAUF_EVENTS_TOTAL slots of the server. When a cap is taken, the
 * poll answers 429 at once instead of waiting. 0 turns a cap off.
 *
 * A named lock dies with its database connection, so a worker that is killed
 * or times out frees its slot.
 */
final readonly class EventSlots
{
    public function __construct(
        private Connection $connection,
        private Settings $settings,
    ) {
    }

    /**
     * The locks of the slots the poll holds, or null when a cap is taken and
     * the poll must not wait. Pass the locks to release() in a finally block.
     *
     * @return list<string>|null
     */
    public function acquire(int $listId): ?array
    {
        $locks = [];
        foreach (self::slotGroups($listId, $this->settings) as $slots) {
            // No slots means the cap is off.
            if ($slots === []) {
                continue;
            }

            $lock = $this->takeFreeSlot($slots);
            if ($lock === null) {
                $this->release($locks);

                return null;
            }

            $locks[] = $lock;
        }

        return $locks;
    }

    /**
     * The name of the first free slot, or null when every slot is taken.
     *
     * @param list<string> $slots
     */
    private function takeFreeSlot(array $slots): ?string
    {
        foreach ($slots as $name) {
            // 1 = acquired, 0 = held by another connection, NULL = an error in the lock thread of MariaDB.
            $result = $this->connection->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $name]);
            if ($result === 1 || $result === '1') {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param list<string> $locks
     */
    public function release(array $locks): void
    {
        foreach ($locks as $name) {
            $this->connection->executeQuery('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
        }
    }

    /**
     * The slots of the list, then the slots of the server: a poll holds one
     * of each. A name is at most 63 characters: MariaDB reads 64.
     *
     * @return list<list<string>>
     */
    private static function slotGroups(int $listId, Settings $settings): array
    {
        $groups = [];
        foreach ([["wek:events:list:$listId:", $settings->eventsPerList], ['wek:events:total:', $settings->eventsTotal]] as [$prefix, $count]) {
            $group = [];
            for ($slot = 0; $slot < $count; ++$slot) {
                $group[] = $prefix.$slot;
            }
            $groups[] = $group;
        }

        return $groups;
    }
}
