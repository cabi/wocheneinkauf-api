# State machines

All transitions below are observable through the API or cleanup jobs. Every
guard follows the corrected rules of `01-spec.md`; the guard names spell out
the rule so the diagrams stay self-contained.

## List lifecycle
```mermaid
stateDiagram-v2
 [*] --> created: POST /lists succeeds, revision=0
 [*] --> empty: POST /lists succeeds, revision=0
 empty --> active: first item is committed
 active --> active: item/photo/list mutation, revision += 1
 active --> empty: last item removed (a done item counts as an item, a remembered photo does not)
 empty --> deleted: cleanup: no items and last_access_at < now - CLEANUP_EMPTY_DAYS
 active --> deleted: cleanup: has items and last_access_at < now - CLEANUP_IDLE_DAYS
 deleted --> [*]: delete list row and photo directory
 state deleted {
  [*] --> waiters404: waiting /events returns 404
  waiters404 --> filesRemoved: orphan files and directory removed
 }
```

The two cleanup rules count items only, done items included. A list with
remembered photos and no items counts as empty (`app/store.py:1130-1137`).

## Item lifecycle
```mermaid
stateDiagram-v2
 [*] --> open: add new item, created[] contains full Item
 open --> done: PATCH done=true, item rev and list revision change
 done --> open: PATCH done=false
 done --> open: duplicate add revives, counts as created and gets new rev
 open --> open: edit text/note/author/photo, item rev changes
 done --> done: edit content, item rev changes
 open --> open: move, list revision changes, item rev unchanged
 open --> transferred: transfer moves the item to the target list, done flag unchanged
 done --> transferred: transfer moves the item to the target list, done flag unchanged
 transferred --> [*]: row moves to the target list, id is retained
 [*] --> open: valid transfer inserts the item, done flag unchanged
 open --> deleted: DELETE item or clear done
 done --> deleted: DELETE item or clear done
 deleted --> [*]: row removed, unremembered photo orphaned
```

## Photo lifecycle
```mermaid
stateDiagram-v2
 [*] --> uploaded: JPEG <=5 MiB and signature valid
 uploaded --> thumbnailPresent: PUT /thumb and no existing thumb
 uploaded --> thumbnailAbsent: no thumb file
 thumbnailAbsent --> thumbnailPresent: valid thumb <=200 KiB
 uploaded --> used: item references photo
 uploaded --> remembered: persist=true (upload, item patch or transfer) and below MAX_PERSISTENT_PHOTOS
 used --> remembered: PATCH item persist=true below the limit
 remembered --> used: forget (DELETE photo or persist=false) while items still reference it
 remembered --> remembered: rename label, remembered photos cannot orphan
 used --> orphaned: last item reference removed and not remembered
 uploaded --> orphaned: unused and not remembered
 orphaned --> uploaded: re-used before grace expires
 orphaned --> deleted: cleanup and orphaned_at < now - PHOTO_GRACE_MINUTES
 deleted --> [*]: delete DB row and .jpg/.thumb.jpg files
 uploaded --> uploaded: persist=true at/over MAX_PERSISTENT_PHOTOS stays unremembered, photo_limit_reached=true in the response
 used --> used: persist=true denied at the limit: 409 photo_limit
```

## Transfer receipt lifecycle
```mermaid
stateDiagram-v2
 [*] --> created: transfer transaction commits receipt
 created --> created: same operation_id returns original result, no write
 created --> undone: undo within 1 hour and source/target unchanged
 undone --> undone: repeated undo is idempotent
 created --> expired: now >= created_at + 1 hour
 expired --> pruned: receipt cleanup removes row
 undone --> [*]: item row moves back to the source list, unused target photo orphaned
 pruned --> [*]
```

Undo updates the same item row in place: list, text, emoji, creation time,
author, done flag, photo, position and note go back to the snapshot, and
nothing is removed from `items`. A target photo that no item references any
more is forgotten and orphaned (`app/store.py:949-974`).

## Bundle lifecycle
```mermaid
stateDiagram-v2
 [*] --> valid: POST /bundles stores sealed token and expiry
 valid --> valid: GET resolves all existing lists in insertion order
 valid --> partiallyResolved: one or more referenced lists vanish
 partiallyResolved --> partiallyResolved: GET omits vanished lists
 partiallyResolved --> [*]: no lists left to resolve, GET answers 404 bundle_not_found (row remains until expiry)
 valid --> expired: now >= expires_at (BUNDLE_DAYS)
 partiallyResolved --> expired: now >= expires_at
 expired --> [*]: cleanup deletes expired bundle row
```

## Long-poll waiter
```mermaid
stateDiagram-v2
 [*] --> checking: GET /events?since=N
 checking --> woken: current revision > N
 checking --> waiting: current revision <= N and list exists
 waiting --> polled: PHP port (accepted deviation), DB revision poll about once per second
 polled --> woken: revision > N
 polled --> waiting: revision <= N
 waiting --> timeout: LONG_POLL_SECONDS elapsed
 timeout --> [*]: 200 {revision: current}
 waiting --> deleted: list row disappears
 deleted --> [*]: 404 {detail:list_not_found}
 woken --> [*]: 200 {revision: current}
```

The state `polled` and the transition from `waiting` to `polled` describe the
PHP port, an accepted deviation: the port reads the list revision in the
database about once per second (`src/Events/RevisionPoller.php:17-18`,
`01-spec.md`, "Differences unavoidable in the target"). The Python server
keeps the waiter asleep until an in-process notifier wakes it after a write
(`app/notifier.py:12-61`).

## Rate-limit bucket
```mermaid
stateDiagram-v2
 [*] --> allowed: limit=0 or token available
 allowed --> allowed: consume token, refill capped at capacity
 allowed --> limited: request would exceed capacity
 limited --> limited: request denied, no token consumed
 limited --> allowed: refill reaches one token
 limited --> limited: request answered 429 {detail:rate_limited} + Retry-After
```
