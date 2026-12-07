<?php

declare(strict_types=1);

namespace App\Store;

use App\Config\Settings;
use App\Exception\Conflict;
use App\Exception\EmptyText;
use App\Exception\ItemChanged;
use App\Exception\ItemNotFound;
use App\Exception\LabelRequired;
use App\Exception\ListNotFound;
use App\Exception\NotAPhoto;
use App\Exception\PhotoLimitReached;
use App\Exception\PhotoNotFound;
use App\Exception\ThumbnailExists;
use App\Links\LinkParser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\CleanCode\BooleanArgumentFlag;
use PHPMD\Rule\CleanCode\ErrorControlOperator;
use PHPMD\Rule\Design\CouplingBetweenObjects;
use PHPMD\Rule\Design\ExcessiveClassComplexity;
use PHPMD\Rule\Design\TooManyMethods;
use PHPMD\Rule\Design\TooManyPublicMethods;
use Psr\Log\LoggerInterface;

/**
 * The store behind the API: one DBAL connection, the operations of app/store.py under
 * their Python names in camelCase (plan decision 11).
 *
 * Writes that change a list run in one transaction with the list row locked
 * (plan decision 6): writeList() takes the lock, bump() raises the revision.
 *
 * The store is one facade with all the Python operations and their exceptions, so the
 * size, complexity and coupling rules do not apply to this class.
 *
 * @phpstan-type Item array{id: int, text: string, emoji: string|null, created_at: int, author: string|null, done: bool, photo: array{id: int, name: string, thumb: bool}|null, link: string|null, note: string|null, rev: int}
 * @phpstan-type Photo array{id: int, name: string, label: string|null, thumb: bool, created_at: int}
 * @phpstan-type TextEmoji array{string, string|null}
 */
#[SuppressWarnings(TooManyMethods::class)]
#[SuppressWarnings(TooManyPublicMethods::class)]
#[SuppressWarnings(CouplingBetweenObjects::class)]
#[SuppressWarnings(ExcessiveClassComplexity::class)]
final class Store
{
    private const DAY = 86400;

    /** Undo receipts live this long (Python's TRANSFER_TTL). */
    private const TRANSFER_TTL = 3600;

    /** A list's last_access_at moves at most once per interval. */
    private const TOUCH_INTERVAL = 3600;

    private const IMAGE_NAME = '/^[0-9a-f]{32}\.jpg$/D';
    private const THUMB_SUFFIX = '.thumb.jpg';

    /** A photo that no item shows and that the client did not remember. */
    private const UNUSED = 'persistent = 0 AND NOT EXISTS (SELECT 1 FROM items WHERE items.photo_id = photos.id)';

    private const ITEM_SELECT = 'SELECT i.id, i.text, i.emoji, i.created_at, i.author, i.done, '
        .'p.id AS photo_id, p.name AS photo_name, p.has_thumb, i.note, i.rev '
        .'FROM items i LEFT JOIN photos p ON p.id = i.photo_id';

    private const PHOTO_COLUMNS = 'id, name, label, has_thumb, created_at';

    public function __construct(
        private readonly Connection $connection,
        private readonly LinkParser $links,
        private readonly Settings $settings,
        private readonly LoggerInterface $logger,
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
     * Adds items to the list (Python's `add_items`).
     *
     * A text that is in the list as an open item is skipped and counted. A text that is
     * in the list as a done item revives that item: done off, with the new author, emoji
     * and creation time. Every created item gets $note; a revived item keeps its note
     * when $note is null.
     *
     * @param list<TextEmoji> $parts
     *
     * @return array{list<Item>, int, int} the created items, the skipped parts and the revision
     */
    public function addItems(int $listId, array $parts, ?string $author, int $now, ?string $note = null): array
    {
        if ($parts === []) {
            throw new EmptyText();
        }

        return $this->writeList($listId, function () use ($listId, $parts, $author, $now, $note): array {
            $createdIds = [];
            $skipped = 0;

            foreach ($parts as [$text, $emoji]) {
                $textKey = $this->textKey($text);
                $id = $this->reviveDoneItem($listId, $textKey, $emoji, $author, $now, $note)
                    ?? $this->insertItem($listId, $text, $textKey, $emoji, $author, $now, $note);
                if ($id === null) {
                    ++$skipped;

                    continue;
                }

                $createdIds[] = $id;
            }

            $revision = $createdIds === [] ? $this->current($listId) : $this->bump($listId);
            $this->stamp($revision, $createdIds);

            return [array_map($this->fetchItem(...), $createdIds), $skipped, $revision];
        });
    }

    /**
     * Changes the text, the done flag, the note and/or the remembering of an item
     * (Python's `update_item`). Null leaves a value as it is; a note counts as
     * changed only when $noteGiven is true (null then clears it); persisting needs a
     * photo item.
     *
     * $base is the item revision the client last saw; another value means the item
     * changed in between (ItemChanged).
     *
     * @param TextEmoji|null $textEmoji
     *
     * @return Item
     */
    #[SuppressWarnings(BooleanArgumentFlag::class)]
    public function updateItem(
        int $listId,
        int $itemId,
        ?array $textEmoji,
        ?bool $done,
        ?bool $persist = null,
        int $maxPersistent = 0,
        ?string $note = null,
        bool $noteGiven = false,
        ?int $base = null,
    ): array
    {
        if ($textEmoji === null && $done === null && $persist === null && !$noteGiven) {
            throw new \ValueError('nothing to change');
        }

        return $this->writeList(
            $listId,
            fn (): array => $this->changeItem($listId, $itemId, $textEmoji, $done, $persist, $maxPersistent, $note, $noteGiven, $base),
        );
    }

    /**
     * The locked part of updateItem().
     *
     * @param TextEmoji|null $textEmoji
     *
     * @return Item
     */
    private function changeItem(
        int $listId,
        int $itemId,
        ?array $textEmoji,
        ?bool $done,
        ?bool $persist,
        int $maxPersistent,
        ?string $note,
        bool $noteGiven,
        ?int $base,
    ): array
    {
        $item = $this->itemToChange($listId, $itemId, $persist, $base);

        $text = (string) $item['text'];
        $emoji = self::text($item['emoji']);
        $sets = [];
        $params = [];

        if ($textEmoji !== null) {
            [$text, $emoji] = $textEmoji;
            if ($text === '' && $item['photo_id'] === null) {
                throw new EmptyText();
            }

            array_push($sets, 'text = ?', 'text_key = ?', 'emoji = ?');
            array_push($params, $text, $this->textKey($text), $emoji);
        }
        if ($done !== null) {
            $sets[] = 'done = ?';
            $params[] = (int) $done;
        }
        if ($noteGiven) {
            $sets[] = 'note = ?';
            $params[] = $note;
        }

        if ($persist !== null) {
            $this->applyPersist($listId, (int) $item['photo_id'], $text, $emoji, (bool) $item['persistent'], $persist, $maxPersistent);
        }
        $this->saveItem($listId, $itemId, $sets, $params);

        $revision = $this->bump($listId);
        $this->stamp($revision, [$itemId]);

        return $this->fetchItem($itemId);
    }

    /**
     * The item a change applies to, after the checks every change passes: the
     * item belongs to the list, it still has the revision the client saw
     * ($base), and it is a photo item when it is to be remembered.
     *
     * @return array<string, int|string|null>
     */
    private function itemToChange(int $listId, int $itemId, ?bool $persist, ?int $base): array
    {
        $item = $this->row(
            'SELECT i.text, i.emoji, i.photo_id, i.rev, p.persistent FROM items i '
            .'LEFT JOIN photos p ON p.id = i.photo_id WHERE i.id = ? AND i.list_id = ?',
            [$itemId, $listId],
        );
        if ($item === false) {
            throw new ItemNotFound();
        }
        if ($base !== null && (int) $item['rev'] !== $base) {
            throw new ItemChanged();
        }
        if ($persist !== null && $item['photo_id'] === null) {
            throw new NotAPhoto();
        }

        return $item;
    }

    /**
     * Deletes an item (Python's `delete_item`). A photo left without items is marked
     * orphaned, unless it is remembered. $base is the item revision the client last
     * saw; another value means the item changed in between (ItemChanged).
     */
    public function deleteItem(int $listId, int $itemId, int $now, ?int $base = null): int
    {
        return $this->writeList($listId, function () use ($listId, $itemId, $now, $base): int {
            $item = $this->row('SELECT photo_id, rev FROM items WHERE id = ? AND list_id = ?', [$itemId, $listId]);
            if ($item === false) {
                throw new ItemNotFound();
            }
            if ($base !== null && (int) $item['rev'] !== $base) {
                throw new ItemChanged();
            }

            $this->connection->executeStatement('DELETE FROM items WHERE id = ? AND list_id = ?', [$itemId, $listId]);
            $this->orphanUnused([$item['photo_id']], $now);

            return $this->bump($listId);
        });
    }

    /**
     * Puts an item right after another one, or first (Python's `move_item`).
     *
     * Renumbers the whole list in one transaction: lists are short, and a concurrent
     * move wins or loses as a whole.
     */
    public function moveItem(int $listId, int $itemId, ?int $afterId): int
    {
        return $this->writeList($listId, function () use ($listId, $itemId, $afterId): int {
            $ids = [];
            foreach ($this->rows('SELECT id FROM items WHERE list_id = ? ORDER BY position, id', [$listId]) as $row) {
                $ids[] = (int) $row['id'];
            }
            if (!\in_array($itemId, $ids, true) || ($afterId !== null && !\in_array($afterId, $ids, true))) {
                throw new ItemNotFound();
            }

            $ids = array_values(array_diff($ids, [$itemId]));
            $index = $afterId === null ? 0 : (int) array_search($afterId, $ids, true) + 1;
            array_splice($ids, $index, 0, [$itemId]);

            foreach ($ids as $position => $id) {
                $this->connection->executeStatement('UPDATE items SET position = ? WHERE id = ?', [$position, $id]);
            }

            return $this->bump($listId);
        });
    }

    /**
     * Deletes the done items of the list (Python's `delete_done`).
     *
     * @return array{int, int} the number of deleted items and the revision
     */
    public function deleteDone(int $listId, int $now): array
    {
        return $this->writeList($listId, function () use ($listId, $now): array {
            $photoIds = array_column($this->rows('SELECT photo_id FROM items WHERE list_id = ? AND done = 1', [$listId]), 'photo_id');
            if ($photoIds === []) {
                return [0, $this->current($listId)];
            }

            $deleted = (int) $this->connection->executeStatement('DELETE FROM items WHERE list_id = ? AND done = 1', [$listId]);
            $this->orphanUnused($photoIds, $now);

            return [$deleted, $this->bump($listId)];
        });
    }

    /**
     * Adds a photo and its item (Python's `add_photo`).
     *
     * A remembered photo appears in the list's photos with its label. When the list
     * already remembers $maxPersistent photos (0 is no limit), the photo is added
     * without being remembered, and the third return value says so.
     *
     * The persist flag is the Python keyword argument; the store tests pin this signature.
     *
     * @return array{Item, int, bool} the item, the revision and whether the limit was reached
     */
    #[SuppressWarnings(BooleanArgumentFlag::class)]
    public function addPhoto(int $listId, string $caption, ?string $emoji, ?string $author, string $name, int $now, bool $persist = false, int $maxPersistent = 0): array
    {
        self::checkImageName($name);
        if ($persist && $caption === '') {
            throw new LabelRequired();
        }

        return $this->writeList($listId, function () use ($listId, $caption, $emoji, $author, $name, $now, $persist, $maxPersistent): array {
            $limitReached = $persist && !$this->belowLimit($listId, $maxPersistent);
            $remember = $persist && !$limitReached;

            $this->connection->executeStatement(
                'INSERT INTO photos (list_id, name, label, persistent, created_at) VALUES (?, ?, ?, ?, ?)',
                [$listId, $name, $remember ? $this->displayLabel($caption, $emoji) : null, $remember ? 1 : 0, $now],
            );
            $photoId = (int) $this->connection->lastInsertId();
            $itemId = $this->insertPhotoItem($listId, $photoId, $caption, $emoji, $author, $now);
            $revision = $this->bump($listId);
            $this->stamp($revision, [$itemId]);

            return [$this->fetchItem($itemId), $revision, $limitReached];
        });
    }

    /**
     * Adds an item that shows an existing photo (Python's `add_photo_item`), for a
     * photo the client reuses. The photo is no longer orphaned.
     *
     * Without $textEmoji the item gets the label, split into text and emoji by
     * $resolve; a photo without label gives an empty text.
     *
     * @param TextEmoji|null $textEmoji
     * @param \Closure(string): TextEmoji $resolve
     *
     * @return array{Item, int} the item and the revision
     */
    public function addPhotoItem(int $listId, int $photoId, ?array $textEmoji, ?string $author, int $now, \Closure $resolve, ?string $note = null): array
    {
        return $this->writeList($listId, function () use ($listId, $photoId, $textEmoji, $author, $now, $resolve, $note): array {
            $label = $this->scalar('SELECT label FROM photos WHERE id = ? AND list_id = ?', [$photoId, $listId]);
            if ($label === false) {
                throw new PhotoNotFound();
            }

            $this->connection->executeStatement('UPDATE photos SET orphaned_at = NULL WHERE id = ?', [$photoId]);
            $textEmoji ??= $label === null || $label === '' ? ['', null] : $resolve((string) $label);
            [$text, $emoji] = $textEmoji;
            $itemId = $this->insertPhotoItem($listId, $photoId, $text, $emoji, $author, $now, $note);
            $revision = $this->bump($listId);
            $this->stamp($revision, [$itemId]);

            return [$this->fetchItem($itemId), $revision];
        });
    }

    /**
     * Sets the thumbnail flag of a photo (Python's `set_thumb`).
     *
     * $place receives the photo name inside the transaction, after the flag is set, to
     * put the thumbnail file in place while the photo row is locked. When $place throws,
     * the transaction rolls back and the error goes up unchanged.
     *
     * @param \Closure(string): void|null $place
     *
     * @return array{string, int} the photo name and the revision
     */
    public function setThumb(int $listId, int $photoId, ?\Closure $place = null): array
    {
        return $this->writeList($listId, function () use ($listId, $photoId, $place): array {
            $photo = $this->row('SELECT name, has_thumb FROM photos WHERE id = ? AND list_id = ? AND orphaned_at IS NULL', [$photoId, $listId]);
            if ($photo === false) {
                throw new PhotoNotFound();
            }
            if ((bool) $photo['has_thumb']) {
                throw new ThumbnailExists();
            }

            $this->connection->executeStatement('UPDATE photos SET has_thumb = 1 WHERE id = ?', [$photoId]);
            $revision = $this->bump($listId);
            if ($place !== null) {
                $place((string) $photo['name']);
            }

            return [(string) $photo['name'], $revision];
        });
    }

    /**
     * Whether the photo of a list has a thumbnail (Python's `photo_file`); null when
     * the list has no photo of that name or the name is invalid.
     */
    public function photoFile(int $listId, string $name): ?bool
    {
        if (!self::isImageName($name)) {
            return null;
        }

        $hasThumb = $this->scalar('SELECT has_thumb FROM photos WHERE list_id = ? AND name = ?', [$listId, $name]);

        return $hasThumb === false ? null : (bool) $hasThumb;
    }

    /**
     * Gives a remembered photo a new label (Python's `rename_photo`); every item that
     * shows the photo gets the new text and emoji.
     *
     * @return array{Photo, int} the photo and the revision
     */
    public function renamePhoto(int $listId, int $photoId, string $text, ?string $emoji): array
    {
        return $this->writeList($listId, function () use ($listId, $photoId, $text, $emoji): array {
            // Like UPDATE ... RETURNING in Python: the row is read back with the same conditions.
            $this->connection->executeStatement(
                'UPDATE photos SET label = ? WHERE id = ? AND list_id = ? AND persistent = 1',
                [$this->displayLabel($text, $emoji), $photoId, $listId],
            );
            $photo = $this->row('SELECT '.self::PHOTO_COLUMNS.' FROM photos WHERE id = ? AND list_id = ? AND persistent = 1', [$photoId, $listId]);
            if ($photo === false) {
                throw new PhotoNotFound();
            }

            // Photo items are outside the unique index, so the text may equal another item's text.
            $this->connection->executeStatement(
                'UPDATE items SET text = ?, text_key = ?, emoji = ? WHERE list_id = ? AND photo_id = ?',
                [$text, $this->textKey($text), $emoji, $listId, $photoId],
            );
            $revision = $this->bump($listId);
            $this->connection->executeStatement('UPDATE items SET rev = ? WHERE list_id = ? AND photo_id = ?', [$revision, $listId, $photoId]);

            return [$this->photo($photo), $revision];
        });
    }

    /** Stops remembering a photo (Python's `forget_photo`). The photo becomes orphaned when no item shows it. */
    public function forgetPhoto(int $listId, int $photoId, int $now): int
    {
        return $this->writeList($listId, function () use ($listId, $photoId, $now): int {
            $forgotten = (int) $this->connection->executeStatement(
                'UPDATE photos SET persistent = 0, label = NULL WHERE id = ? AND list_id = ? AND persistent = 1',
                [$photoId, $listId],
            );
            if ($forgotten === 0) {
                throw new PhotoNotFound();
            }

            $this->orphanUnused([$photoId], $now);

            return $this->bump($listId);
        });
    }

    /**
     * Deletes the lists that were empty for $emptyDays days and the lists with items
     * that nobody accessed for $idleDays days (Python's `delete_expired`); 0 turns a
     * rule off. Done items count as items.
     *
     * Expired share bundles and old undo receipts go in the same transaction. Items
     * and photos go via the foreign keys.
     *
     * @return list<int> the ids of the deleted lists, sorted
     */
    public function deleteExpired(int $now, int $emptyDays, int $idleDays): array
    {
        $hasItems = 'EXISTS (SELECT 1 FROM items WHERE items.list_id = lists.id)';
        $rules = [];
        $params = [];

        if ($emptyDays > 0) {
            $rules[] = '(last_access_at < ? AND NOT '.$hasItems.')';
            $params[] = $now - $emptyDays * self::DAY;
        }
        if ($idleDays > 0) {
            $rules[] = '(last_access_at < ? AND '.$hasItems.')';
            $params[] = $now - $idleDays * self::DAY;
        }

        return $this->connection->transactional(function () use ($rules, $params, $now): array {
            $this->connection->executeStatement('DELETE FROM item_transfers WHERE created_at <= ?', [$now - self::TRANSFER_TTL]);
            $this->connection->executeStatement('DELETE FROM bundles WHERE expires_at <= ?', [$now]);
            if ($rules === []) {
                return [];
            }

            // MariaDB has no DELETE ... RETURNING. The ids are read under lock, so the rules
            // decide here, at the end of the transaction, as they do in Python's DELETE.
            $ids = array_map(intval(...), array_column(
                $this->rows('SELECT id FROM lists WHERE '.implode(' OR ', $rules).' FOR UPDATE', $params),
                'id',
            ));
            $this->deleteRows('lists', $ids);
            sort($ids);

            return $ids;
        });
    }

    /**
     * Deletes the orphaned photos that were orphaned before $before (Python's
     * `delete_orphaned_photos`) and returns their list ids and names, sorted, for
     * removePhotoFiles().
     *
     * @return list<array{int, string}>
     */
    public function deleteOrphanedPhotos(int $before): array
    {
        return $this->connection->transactional(function () use ($before): array {
            // "Unused" is checked again under lock, so a photo that an undo just took back is never removed.
            $rows = $this->rows('SELECT id, list_id, name FROM photos WHERE orphaned_at < ? AND '.self::UNUSED.' FOR UPDATE', [$before]);
            $this->deleteRows('photos', array_map(intval(...), array_column($rows, 'id')));

            $photos = array_map(
                fn (array $row): array => [(int) $row['list_id'], (string) $row['name']],
                $rows,
            );
            sort($photos);

            return $photos;
        });
    }

    /** The path of a photo file; the caller creates the parent directory (Python's `image_path`). */
    public function imagePath(int $listId, string $name): string
    {
        self::checkImageName($name);

        return $this->listDir($listId).'/'.$name;
    }

    /** The path of a photo's thumbnail (Python's `thumb_path`). */
    public function thumbPath(int $listId, string $name): string
    {
        self::checkImageName($name);

        return $this->listDir($listId).'/'.substr($name, 0, -\strlen('.jpg')).self::THUMB_SUFFIX;
    }

    /**
     * Removes the files of deleted photos (Python's `remove_photo_files`), after the
     * commit: a crash in between leaves a file without a row, never a row without a
     * file. A file that cannot be removed is logged and left.
     *
     * @param list<array{int, string}> $photos the list id and name of each photo
     */
    #[SuppressWarnings(ErrorControlOperator::class)]
    public function removePhotoFiles(array $photos): void
    {
        foreach ($photos as [$listId, $name]) {
            if (!self::isImageName($name)) {
                continue;
            }

            // The @ keeps a failed unlink() from raising a warning, as Python only logs it.
            foreach ([$this->imagePath($listId, $name), $this->thumbPath($listId, $name)] as $path) {
                if (is_file($path) && !@unlink($path)) {
                    $this->logger->warning('could not remove image {name}', ['name' => basename($path)]);
                }
            }
        }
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

        return $this->current($listId);
    }

    /** The revision of a list (Python's `_current`). */
    private function current(int $listId): int
    {
        return (int) $this->scalar('SELECT revision FROM lists WHERE id = ?', [$listId]);
    }

    /**
     * Gives the items the new revision of their list (Python's `_stamp`).
     *
     * @param list<int> $itemIds
     */
    private function stamp(int $revision, array $itemIds): void
    {
        foreach ($itemIds as $itemId) {
            $this->connection->executeStatement('UPDATE items SET rev = ? WHERE id = ?', [$revision, $itemId]);
        }
    }

    /** The position after the last item of the list (Python's `_end_position`). */
    private function endPosition(int $listId): int
    {
        return (int) $this->scalar('SELECT COALESCE(MAX(position) + 1, 0) FROM items WHERE list_id = ?', [$listId]);
    }

    /**
     * The item as the API returns it (Python's `_fetch_item`).
     *
     * @return Item
     */
    private function fetchItem(int $itemId): array
    {
        /** @var array<string, int|string|null> $row */
        $row = $this->connection->fetchAssociative(self::ITEM_SELECT.' WHERE i.id = ?', [$itemId]);

        return $this->item($row);
    }

    /**
     * Turns the done item with the text back into an open one (Python's `add_items`
     * revive), or returns null when the list has no such done item. A revived item
     * keeps its note unless $note has a value.
     */
    private function reviveDoneItem(int $listId, string $textKey, ?string $emoji, ?string $author, int $now, ?string $note): ?int
    {
        $id = $this->scalar('SELECT id FROM items WHERE list_id = ? AND text_key = ? AND done = 1 AND photo_id IS NULL', [$listId, $textKey]);
        if ($id === false) {
            return null;
        }

        $this->connection->executeStatement(
            'UPDATE items SET done = 0, author = ?, created_at = ?, emoji = ?, note = COALESCE(?, note) WHERE id = ?',
            [$author, $now, $emoji, $note, $id],
        );

        return (int) $id;
    }

    /**
     * Inserts an item at the end of the list, or returns null when the text is already
     * in the list: the unique index on (list_id, text_key, dupe_key) is the backstop
     * for writers that do not hold the list lock (plan decision 6). InnoDB rolls back
     * only the failing statement, so the transaction goes on.
     */
    private function insertItem(int $listId, string $text, string $textKey, ?string $emoji, ?string $author, int $now, ?string $note): ?int
    {
        try {
            $this->connection->executeStatement(
                'INSERT INTO items (list_id, text, text_key, emoji, created_at, author, position, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$listId, $text, $textKey, $emoji, $now, $author, $this->endPosition($listId), $note],
            );
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return (int) $this->connection->lastInsertId();
    }

    /** Inserts an item that shows a photo (Python's `_insert_photo_item`); photo items are outside the unique index. */
    private function insertPhotoItem(int $listId, int $photoId, string $text, ?string $emoji, ?string $author, int $now, ?string $note = null): int
    {
        $this->connection->executeStatement(
            'INSERT INTO items (list_id, text, text_key, emoji, created_at, author, photo_id, position, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$listId, $text, $this->textKey($text), $emoji, $now, $author, $photoId, $this->endPosition($listId), $note],
        );

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Starts or stops remembering the photo of an item (the persist part of Python's
     * `update_item`): remembering needs a text and a free slot in the list.
     */
    private function applyPersist(int $listId, int $photoId, string $text, ?string $emoji, bool $persistent, bool $persist, int $maxPersistent): void
    {
        if ($persist && !$persistent) {
            if ($text === '') {
                throw new LabelRequired();
            }
            if (!$this->belowLimit($listId, $maxPersistent)) {
                throw new PhotoLimitReached();
            }

            $this->connection->executeStatement(
                'UPDATE photos SET persistent = 1, label = ?, orphaned_at = NULL WHERE id = ?',
                [$this->displayLabel($text, $emoji), $photoId],
            );

            return;
        }

        if ($persistent && !$persist) {
            $this->connection->executeStatement('UPDATE photos SET persistent = 0, label = NULL WHERE id = ?', [$photoId]);
        }
    }

    /**
     * Saves the changed columns of an item. The unique index rejects a text that is
     * already in the list, like the IntegrityError in Python's `update_item`.
     *
     * @param list<string> $sets
     * @param list<int|string|null> $params
     */
    private function saveItem(int $listId, int $itemId, array $sets, array $params): void
    {
        if ($sets === []) {
            return;
        }

        try {
            $this->connection->executeStatement(
                'UPDATE items SET '.implode(', ', $sets).' WHERE id = ? AND list_id = ?',
                [...$params, $itemId, $listId],
            );
        } catch (UniqueConstraintViolationException) {
            throw new Conflict();
        }
    }

    /** Whether the list remembers fewer than $maxPersistent photos (Python's `_below_limit`); 0 is no limit. */
    private function belowLimit(int $listId, int $maxPersistent): bool
    {
        if ($maxPersistent <= 0) {
            return true;
        }

        return (int) $this->scalar('SELECT COUNT(*) FROM photos WHERE list_id = ? AND persistent = 1', [$listId]) < $maxPersistent;
    }

    /**
     * Marks the photos that no item shows any more as orphaned (Python's
     * `_orphan_unused`), unless they are remembered. A photo that an undo gave back
     * stays protected for the undo period.
     *
     * @param list<int|string|null> $photoIds
     */
    private function orphanUnused(array $photoIds, int $now): void
    {
        foreach (array_unique($photoIds) as $photoId) {
            if ($photoId === null) {
                continue;
            }

            $latest = $this->scalar('SELECT MAX(created_at) FROM item_transfers WHERE original_photo_id = ? AND undone = 0', [$photoId]);
            $protectedUntil = $latest === null ? $now : max($now, (int) $latest + self::TRANSFER_TTL);
            $this->connection->executeStatement(
                'UPDATE photos SET orphaned_at = ? WHERE id = ? AND orphaned_at IS NULL AND '.self::UNUSED,
                [$protectedUntil, $photoId],
            );
        }
    }

    /** The label of a remembered photo (Python's `display_label`): the emoji before the text. */
    private function displayLabel(string $text, ?string $emoji): string
    {
        return $emoji === null || $emoji === '' ? $text : $emoji.' '.$text;
    }

    /**
     * Deletes the rows with the given ids.
     *
     * @param list<int> $ids
     */
    private function deleteRows(string $table, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM '.$table.' WHERE id IN ('.implode(', ', array_fill(0, count($ids), '?')).')',
            $ids,
        );
    }

    private static function isImageName(string $name): bool
    {
        return preg_match(self::IMAGE_NAME, $name) === 1;
    }

    /** Photo files are addressed by their name, so the name has to be a generated one (Python's `_check_image_name`). */
    private static function checkImageName(string $name): void
    {
        if (!self::isImageName($name)) {
            throw new \ValueError(sprintf("invalid image name: '%s'", $name));
        }
    }

    private function listDir(int $listId): string
    {
        return rtrim($this->settings->imagesDir, '/').'/'.$listId;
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
