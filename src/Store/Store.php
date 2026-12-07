<?php

declare(strict_types=1);

namespace App\Store;

use App\Exception\Conflict;
use App\Exception\ListNotFound;
use App\Links\LinkParser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * The store behind the API: one DBAL connection, the operations of app/store.py under
 * their Python names in camelCase (plan decision 11).
 *
 * Writes that change a list run in one transaction with the list row locked
 * (plan decision 6): writeList() takes the lock, bump() raises the revision.
 *
 * @phpstan-type Item array{id: int, text: string, emoji: string|null, created_at: int, author: string|null, done: bool, photo: array{id: int, name: string, thumb: bool}|null, link: string|null, note: string|null, rev: int}
 * @phpstan-type Photo array{id: int, name: string, label: string|null, thumb: bool, created_at: int}
 */
final class Store
{
    /** A list's last_access_at moves at most once per interval. */
    private const TOUCH_INTERVAL = 3600;

    private const ITEM_SELECT = 'SELECT i.id, i.text, i.emoji, i.created_at, i.author, i.done, '
        .'p.id AS photo_id, p.name AS photo_name, p.has_thumb, i.note, i.rev '
        .'FROM items i LEFT JOIN photos p ON p.id = i.photo_id';

    private const PHOTO_COLUMNS = 'id, name, label, has_thumb, created_at';

    public function __construct(
        private readonly Connection $connection,
        private readonly LinkParser $links,
    ) {
    }

    /** Creates a list; the key hash is the hashed list code, so a known hash is a conflict. */
    public function createList(string $keyHash, string $name, int $now): int
    {
        try {
            $this->connection->executeStatement(
                'INSERT INTO lists (key_hash, name, revision, created_at, last_access_at) VALUES (?, ?, 0, ?, ?)',
                [$keyHash, $name, $now, $now],
            );
        } catch (UniqueConstraintViolationException) {
            throw new Conflict();
        }

        return (int) $this->connection->lastInsertId();
    }

    public function findList(string $keyHash): ?ListRow
    {
        $row = $this->row('SELECT id, name, revision, created_at, last_access_at FROM lists WHERE key_hash = ?', [$keyHash]);
        if ($row === false) {
            return null;
        }

        return new ListRow(
            (int) $row['id'],
            (string) $row['name'],
            (int) $row['revision'],
            (int) $row['created_at'],
            (int) $row['last_access_at'],
        );
    }

    /**
     * The snapshot of a list: name, items, remembered photos and revision.
     *
     * @return array{string, list<Item>, list<Photo>, int}
     */
    public function getList(int $listId): array
    {
        $list = $this->row('SELECT name, revision FROM lists WHERE id = ?', [$listId]);
        if ($list === false) {
            throw new ListNotFound();
        }

        $items = array_map(
            $this->item(...),
            $this->rows(self::ITEM_SELECT.' WHERE i.list_id = ? ORDER BY i.position, i.id', [$listId]),
        );
        $photos = array_map(
            $this->photo(...),
            $this->rows(
                'SELECT '.self::PHOTO_COLUMNS.' FROM photos WHERE list_id = ? AND persistent = 1 ORDER BY created_at DESC, id DESC',
                [$listId],
            ),
        );

        return [(string) $list['name'], $items, $photos, (int) $list['revision']];
    }

    /** Renames the list and raises its revision. */
    public function rename(int $listId, string $name): int
    {
        return $this->writeList($listId, function () use ($listId, $name): int {
            $this->connection->executeStatement('UPDATE lists SET name = ? WHERE id = ?', [$name, $listId]);

            return $this->bump($listId);
        });
    }

    public function revision(int $listId): ?int
    {
        $revision = $this->scalar('SELECT revision FROM lists WHERE id = ?', [$listId]);

        return $revision === false ? null : (int) $revision;
    }

    /** Marks the list accessed, unless it was accessed within the last hour. The revision stays. */
    public function touch(int $listId, int $now): void
    {
        $this->connection->executeStatement(
            'UPDATE lists SET last_access_at = ? WHERE id = ? AND last_access_at < ?',
            [$now, $listId, $now - self::TOUCH_INTERVAL],
        );
    }

    /**
     * The duplicate-check key of an item text: the text without its links (a text of
     * links only keeps them), case-folded like Python's str.casefold().
     *
     * mb_convert_case() implements the Unicode case folding that Python uses; the
     * folding tables come from libmbfl, so characters added to Unicode after its
     * release may fold differently.
     */
    public function textKey(string $text): string
    {
        $withoutLinks = $this->links->stripLinks($text);

        return mb_convert_case($withoutLinks === '' ? $text : $withoutLinks, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * Runs a write on a list in one transaction, after locking the list row.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function writeList(int $listId, \Closure $work): mixed
    {
        return $this->connection->transactional(function () use ($listId, $work): mixed {
            if ($this->scalar('SELECT id FROM lists WHERE id = ? FOR UPDATE', [$listId]) === false) {
                throw new ListNotFound();
            }

            return $work();
        });
    }

    /** Raises the revision of the list and returns the new value. */
    private function bump(int $listId): int
    {
        $this->connection->executeStatement('UPDATE lists SET revision = revision + 1 WHERE id = ?', [$listId]);

        return (int) $this->scalar('SELECT revision FROM lists WHERE id = ?', [$listId]);
    }

    /**
     * The item JSON of an ITEM_SELECT row (Python's `_item`).
     *
     * @param array<string, int|string|null> $row
     *
     * @return Item
     */
    private function item(array $row): array
    {
        $text = (string) $row['text'];
        $note = self::text($row['note']);

        return [
            'id' => (int) $row['id'],
            'text' => $text,
            'emoji' => self::text($row['emoji']),
            'created_at' => (int) $row['created_at'],
            'author' => self::text($row['author']),
            'done' => (bool) $row['done'],
            'photo' => $row['photo_id'] === null ? null : [
                'id' => (int) $row['photo_id'],
                'name' => (string) $row['photo_name'],
                'thumb' => (bool) $row['has_thumb'],
            ],
            'link' => $this->links->itemLink($text, $note),
            'note' => $note,
            'rev' => (int) $row['rev'],
        ];
    }

    /**
     * The remembered-photo JSON of a PHOTO_COLUMNS row (Python's `_photo`).
     *
     * @param array<string, int|string|null> $row
     *
     * @return Photo
     */
    private function photo(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'label' => self::text($row['label']),
            'thumb' => (bool) $row['has_thumb'],
            'created_at' => (int) $row['created_at'],
        ];
    }

    private static function text(int|string|null $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * PDO returns integer columns as int or as a numeric string, depending on the driver,
     * so a column is int|string|null here and the code above casts.
     *
     * @param list<string|int> $params
     *
     * @return array<string, int|string|null>|false false when there is no row
     */
    private function row(string $sql, array $params): array|false
    {
        /** @var array<string, int|string|null>|false $row */
        $row = $this->connection->fetchAssociative($sql, $params);

        return $row;
    }

    /**
     * @param list<string|int> $params
     *
     * @return list<array<string, int|string|null>>
     */
    private function rows(string $sql, array $params): array
    {
        /** @var list<array<string, int|string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params);

        return $rows;
    }

    /**
     * @param list<string|int> $params
     *
     * @return int|string|null|false false when there is no row
     */
    private function scalar(string $sql, array $params): int|string|null|false
    {
        /** @var int|string|null|false $value */
        $value = $this->connection->fetchOne($sql, $params);

        return $value;
    }
}
