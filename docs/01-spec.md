# Wocheneinkauf API specification

This document is the normative specification of the Wocheneinkauf API, written
from the Python reference implementation at
[gitlab.com/wocheneinkauf/api](https://gitlab.com/wocheneinkauf/api), tag `v0.0.5`
(see `upstream.json`), and verified against its `app/` and `tests/` directories.
The PHP implementation must reproduce the wire behaviour described here
exactly; where it necessarily differs, the
"Differences unavoidable in the target" section states it.

Paths are written with the prefix `P`, where `P` is `WOCHENEINKAUF_API_PREFIX`
after normalisation: empty or unset means the routes live at the root, any other
value is a leading path segment (`/prefix`), never with a trailing slash
(`app/config.py:75-77`).

## Conventions

- All responses are JSON (`application/json`, UTF-8) except `/privacy`
  (`text/markdown`), `/images/{name}` (`image/jpeg`) and the web client
  (`text/html`, `503`).
- A domain failure is `{"detail": "<key>"}` with the exact key from the Error
  catalogue. These keys are normative; the PHP port must reproduce them
  verbatim.
- Missing or wrong-typed fields are rejected by the framework with status
  `422`. Extra fields are ignored: the request models are plain pydantic
  models with the default configuration (`app/main.py:83-148`), and an
  unknown query parameter is ignored too. A wrong type is a value that
  pydantic cannot coerce. An integer field also takes `true`, `5.0`, `1e3`
  and the strings `"5"`, `" 5 "` or `"5_000"`; a boolean field also takes
  `1`, `0`, `1.0` and the strings `true`, `false`, `1`, `0`, `on`, `off`,
  `yes`, `no`, `t`, `f`, `y` and `n` in any case
  (`src/Http/JsonBody.php:135-223`, `tests/Api/LaxJsonTest.php:139-293`).
  Python answers FastAPI's validation body
  `{"detail": [{"type", "loc", "msg", "input"}]}`. The PHP port answers one
  string, `{"detail": "<loc>: <msg>"}`, for the first error only
  (difference 10). The conditions that trigger `422` are normative, the body
  shape is not.
- Headers: `X-Wocheneinkauf-List` (current list code), `X-Wocheneinkauf-Target-List`
  (transfer target code), `X-Wocheneinkauf-Bundle` (bundle token). Codes are
  never sent in URLs.
- Authentication is capability-based: whoever knows a list code may read and
  write that list. There are no accounts, sessions or passwords.

## Endpoint contract

### GET /healthz

- **Auth:** none.
- **Request:** none.
- **Success:** `200` `{"ok": true}`.
- **Errors:** PHP only: `503` `{"detail": "document root must be public/"}` with
  `Cache-Control: no-store` when the document root of the web server is not
  `public/` (difference 17).
- **Side effects:** none.
- **Tests:** `tests/test_api.py::test_healthz`.
- **Source:** `app/main.py:322-325`.

### GET /info

- **Auth:** none.
- **Request:** none.
- **Success:** `200`
  ```json
  {
    "version": "0.0.1",
    "api_url": "https://lists.example/",
    "share_url": "https://lists.example/",
    "privacy": {"hash": "d6178e1d04c2c52d25ef0d4bd54153b4"},
    "words_hash": "c54ec27430f31060"
  }
  ```
  `version` is the server version (`app/main.py:54`). `api_url` and `share_url`
  are the configured values with a trailing slash stripped, or `null` when the
  variable is unset or empty (`app/config.py:59-61,101-102`). `privacy` is
  `null` when the privacy notice is disabled, otherwise an object with the
  hash that covers all rendered language variants (`app/privacy.py:91-92`).
  `words_hash` is the hash of the word list, see `GET /words`.
- **Errors:** none.
- **Side effects:** none.
- **Tests:** `tests/test_api.py::test_info_defaults`,
  `tests/test_api.py::test_info_urls_and_privacy_off`.
- **Source:** `app/main.py:327-336`.

### GET /words

- **Auth:** none.
- **Request:** none.
- **Success:** `200` `{"hash": "<16 hex chars>", "words": [{"word": "...", "emoji": "..."}, ...]}`.
  The list holds every emoji word of all tables (German and English), deduplicated
  by `word.casefold()`, sorted by the casefolded word
  (`app/emojis.py:417-429`). The hash is the first 16 hex characters of the
  SHA-256 of the canonical JSON of that list (`app/emojis.py:429-432`); a client
  can compare it to decide whether its local emoji data is current.
- **Errors:** none.
- **Side effects:** none.
- **Tests:** `tests/test_api.py::test_words_for_autocompletion`.
- **Source:** `app/main.py:338-341`, `app/emojis.py:417-432`.

### GET /privacy

- **Auth:** none.
- **Request:** query `lang` (`de` or `en`, optional). An unknown `lang` falls
  back to the language picked from `Accept-Language` (`app/landing.py:7-24`),
  and an unacceptable or missing header falls back to `en`.
- **Success:** `200` `text/markdown; charset=utf-8` with header
  `Vary: Accept-Language`. The body is the rendered privacy notice (bundled
  template or the configured `WOCHENEINKAUF_PRIVACY_FILE`).
- **Errors:**
  - `404` `{"detail": "privacy notice disabled"}` when the privacy notice is
    turned off (`app/main.py:343-354`).
- **Side effects:** none.
- **Tests:** `tests/test_api.py::test_privacy_text`, the
  `tests/test_privacy.py` suite (rendering, placeholders, hash, language
  fallback). Missing in source: the `404` when the notice is off, a request
  with an invalid `lang` value.
- **Source:** `app/main.py:343-354`, `app/privacy.py:54-95`,
  `app/landing.py:7-24`.

### POST /lists

- **Auth:** none. Rate limits: the `create_hour` and `create_day` buckets are
  both **peeked** first, then both **consumed**, keyed by the client address;
  see "Rate limits and client address".
- **Request:** body `{"name": "<string>"}`. Missing or non-string `name` is a
  framework `422`. The name is normalised (whitespace runs collapsed to single
  spaces, outer whitespace stripped); empty or longer than 60 characters →
  `400` `{"detail": "name must be 1-60 characters"}` (`app/main.py:198-204`).
- **Success:** `201`
  ```json
  {"code": "x7kt-3m9v-q2rc-58hb-f4jd-6nwp-z0", "name": "Einkauf"}
  ```
  The code is 26 characters from a Crockford-ish alphabet, grouped 4-4-4-4-4-4-2
  (`app/codes.py:14-16,39-42`), drawn from 128 random bits shifted left by two
  (`app/codes.py:22-28`). Only the SHA-256 hash of the normalised
  code is stored (`app/main.py:372-376`, `app/codes.py:44-46`). A hash
  collision draws a new code, up to 3 attempts; then
  `500` `{"detail": "could not create list"}` (`app/main.py:377-380`).
- **Errors:**
  - `400` `{"detail": "name must be 1-60 characters"}` for an empty or
    over-long name.
  - `429` `{"detail": "rate_limited"}` plus `Retry-After` header, when the
    `create_hour` or `create_day` bucket denies.
  - `500` `{"detail": "could not create list"}` after 3 code collisions.
- **Side effects:** one `lists` row (`key_hash`, `name`, `revision = 0`,
  `created_at`, `last_access_at = now`; `app/store.py:427-436`). No write
  bucket is consumed (creating a list needs no existing list).
- **Tests:** `tests/test_api.py::test_create_list`,
  `tests/test_api.py::test_create_list_bad_name`,
  `tests/test_api.py::test_code_accepted_in_any_form`,
  `tests/test_api.py::test_rate_limit_create`,
  `tests/test_api.py::test_rate_limit_create_per_day`,
  `tests/test_api.py::test_api_prefix`,
  `tests/test_store.py::test_create_and_find_list`,
  `tests/test_store.py::test_duplicate_key_hash_conflict`,
  `tests/test_store.py::test_ids_never_reused`,
  `tests/test_codes.py` (code format and normalisation). Missing in source:
  the `500` after 3 collisions.
- **Source:** `app/main.py:356-382`, `app/codes.py:22-46`,
  `app/store.py:427-436`.

### POST /bundles

- **Auth:** none (the caller proves knowledge of at least two list codes).
  Rate limits: the `bundles` bucket is consumed up front, keyed by the client
  address.
- **Request:** body `{"codes": ["<code>", ...]}`. Missing or non-list `codes`
  is a framework `422`. Every code is normalised like a list code
  (`app/codes.py:31-37`); duplicates are dropped keeping the first occurrence.
  Fewer than 2 or more than 20 codes → `422` `{"detail": "bundle_size"}`
  (`app/main.py:384-391`).
- **Success:** `201` `{"token": "<26 chars, ungrouped>"}`. The token is a
  generated code (`app/bundles.py:22-24`); the payload stored is the XOR of the
  normalised codes' JSON with a keystream derived from the token
  (`app/bundles.py:36-43`), keyed by the token's SHA-256 hash
  (`app/bundles.py:27-29`), expiring after `WOCHENEINKAUF_BUNDLE_DAYS` days.
  The database holds neither the codes nor the token in clear
  (`app/store.py:462-470`). A hash collision draws a new token, up to 3
  attempts; then `500` `{"detail": "could not create bundle"}`
  (`app/main.py:405-409`).
- **Headers:** PHP only: `Cache-Control: no-store` on every response of this
  route (difference 15).
- **Errors:**
  - `422` `{"detail": "bundle_size"}` for fewer than 2 or more than 20
    distinct codes.
  - `429` `{"detail": "rate_limited"}` plus `Retry-After` when the `bundles`
    bucket denies.
  - `404` `{"detail": "list_not_found"}` when a code does not resolve to an
    existing list (or a code is invalid); a miss consumes the `not_found`
    bucket first, so a `429` `{"detail": "rate_limited"}` can come instead
    (`app/main.py:391-399`).
  - `500` `{"detail": "could not create bundle"}` after 3 token collisions.
- **Side effects:** one `bundles` row (`app/store.py:462-470`). Reading or
  creating a bundle does not count as list access (no `last_access_at` touch).
- **Tests:** the `tests/test_bundles.py` suite, notably
  `test_create_and_get_bundle`, `test_bundle_codes_are_normalized_and_deduplicated`,
  `test_bundle_size_limits`, `test_bundle_with_unknown_code_is_refused`,
  `test_database_holds_neither_codes_nor_token`,
  `test_bundle_does_not_touch_last_access`, `test_rate_limit_bundles`,
  `test_not_found_limit_covers_bundle_misses`, `test_token_is_normalized_crockford`.
  Missing in source: the `500` after 3 collisions.
- **Source:** `app/main.py:384-411`, `app/bundles.py:22-53`,
  `app/store.py:462-470`.

### GET /bundle

- **Auth:** header `X-Wocheneinkauf-Bundle`. The token is normalised like a
  code; an invalid or absent token resolves to nothing.
- **Request:** none besides the header.
- **Success:** `200` `{"lists": [{"code": "<grouped code>", "name": "..."}, ...]}`.
  The payload is decrypted and each code is resolved against currently existing
  lists at read time; lists deleted since the bundle was created are omitted
  (`app/main.py:413-436`).
- **Headers:** PHP only: `Cache-Control: no-store` on every response of this
  route (difference 15).
- **Errors:**
  - `404` `{"detail": "bundle_not_found"}` when the token is unknown, expired,
    undecryptable, or every list in it has been deleted; a miss consumes the
    `not_found` bucket first, so a `429` `{"detail": "rate_limited"}` can come
    instead (`app/main.py:434-441`).
- **Side effects:** none beyond the `not_found` bucket on a miss. Reading a
  bundle does not count as list access.
- **Tests:** `tests/test_bundles.py::test_unknown_bundle`,
  `tests/test_bundles.py::test_expired_bundle`,
  `tests/test_bundles.py::test_deleted_list_is_left_out_and_empty_bundle_is_gone`,
  `tests/test_bundles.py::test_store_bundle_roundtrip_and_expiry`,
  `tests/test_bundles.py::test_unseal_with_wrong_token_fails`.
- **Source:** `app/main.py:413-442`, `app/store.py:473-481`,
  `app/bundles.py:45-53`.

### GET /list

- **Auth:** `X-Wocheneinkauf-List` header, required. An unknown, invalid or
  missing code consumes the `not_found` bucket and returns
  `404` `{"detail": "list_not_found"}` (`app/main.py:265-291`).
- **Request:** none.
- **Success:** `200`
  ```json
  {
    "name": "Einkauf",
    "items": [
      {"id": 7, "text": "Milch", "emoji": "🥛", "created_at": 1733000000,
       "author": "kim", "done": false,
       "photo": {"id": 3, "name": "9f1c...jpg", "thumb": false},
       "link": "https://example.com/recipe", "note": null, "rev": 14}
    ],
    "photos": [
      {"id": 3, "name": "9f1c...jpg", "label": "🥛 Milch", "thumb": false,
       "created_at": 1733000000}
    ],
    "revision": 17
  }
  ```
  Items are ordered by `position`, then `id` (`app/store.py:67-71,492-508`);
  item keys are `id`, `text`, `emoji` (null when none), `created_at` (integer
  seconds), `author` (null when none), `done` (boolean), `photo` (null or
  `{id, name, thumb}`), `link` (the first link of the note, else of the text,
  else null; `app/links.py:49-52`), `note` (null when none), `rev` (the list
  revision that last created or changed this item; `app/store.py:216-230`).
  `photos` holds only remembered photos (`persistent = 1`), newest first
  (`created_at DESC, id DESC`), each with `id`, `name`, `label`, `thumb`,
  `created_at` (`app/store.py:72,492-508,242-250`).
- **Errors:**
  - `404` `{"detail": "list_not_found"}` for an unknown code (or `429`
    `{"detail": "rate_limited"}` when the `not_found` bucket denies).
- **Side effects:** list `last_access_at` is touched at most once per hour
  (`app/store.py:483-489`); no revision bump, no waiter notification.
- **Tests:** `tests/test_api.py::test_list_not_found`,
  `tests/test_api.py::test_access_is_recorded`,
  `tests/test_api.py::test_list_isolation`,
  `tests/test_api.py::test_item_links`,
  `tests/test_notes.py::test_add_with_note_and_list_shows_it`,
  `tests/test_store.py::test_touch_throttled`,
- **Source:** `app/main.py:444-449`, `app/store.py:492-508`,
  `app/store.py:483-489`, `app/store.py:216-230`.

### PATCH /list

- **Auth:** `X-Wocheneinkauf-List` header; a known list consumes the `writes`
  bucket (keyed by list id).
- **Request:** body `{"name": "<string>"}` with the same validation as
  `POST /lists`: normalised, 1-60 characters, else
  `400` `{"detail": "name must be 1-60 characters"}` (`app/main.py:451-457`).
- **Success:** `200` `{"name": "Neuer Name", "revision": 18}`.
- **Errors:**
  - `400` `{"detail": "name must be 1-60 characters"}`.
  - `404` `{"detail": "list_not_found"}` (unknown code; or `429` through the
    `not_found` bucket).
  - `429` `{"detail": "rate_limited"}` when the `writes` bucket denies.
- **Side effects:** rename, revision bump, long-poll waiters of this list are
  notified (`app/store.py:510-516`, `app/main.py:457-458`).
- **Tests:** `tests/test_api.py::test_rename_bumps_revision`,
  `tests/test_store.py::test_rename_bumps_revision`.
- **Source:** `app/main.py:451-459`, `app/store.py:510-516`.

### POST /items

- **Auth:** `X-Wocheneinkauf-List` header; a known list consumes the `writes`
  bucket.
- **Request:** body with four optional fields:
  | field | type | rule |
  |---|---|---|
  | `text` | string \| null | bulk text; split, normalised, limits below |
  | `author` | string \| null | normalised, truncated to 40 chars, empty → null (`app/main.py:159-160`) |
  | `photo_id` | int \| null | when set, attaches one item to an existing photo instead of bulk mode |
  | `note` | string \| null | CRLF/CR → LF, outer whitespace trimmed, over 1000 chars → `400` `{"detail": "note too long (max 1000 characters)"}`, empty → null (`app/main.py:178-185`) |

  Bulk mode (`photo_id` absent or null): the text is split on commas,
  semicolons and newlines **outside of links** (`app/links.py:64-76`), each
  part is normalised, empty parts are dropped, and at most 50 parts remain
  (`app/main.py:163-167`). Zero parts → `400` `{"detail": "empty text"}`
  (`app/main.py:519`). Per item: links do not count against the 200-character
  text limit, but the raw text may be at most 4000 characters; otherwise
  `400` `{"detail": "text too long (max 200 characters)"}`
  (`app/main.py:170-175`).
  Attach mode (`photo_id` set): `text` is optional; when absent the photo's
  label is reused. The photo must belong to this list, else
  `404` `{"detail": "photo not found"}` (`app/store.py:674-703`).
- **Success:** `200`
  ```json
  {"created": [<item>, ...], "skipped": 3, "revision": 17}
  ```
  `skipped` counts duplicates that already exist as open items. The revision
  bumps once when anything was created; every created item carries that
  revision as its `rev` (`app/store.py:531-584`).
- **Errors:**
  - `400` `{"detail": "empty text"}` when bulk mode yields no part.
  - `400` `{"detail": "text too long (max 200 characters)"}` for a part over
    the limits.
  - `400` `{"detail": "note too long (max 1000 characters)"}`.
  - `404` `{"detail": "photo not found"}` when `photo_id` does not resolve in
    this list.
  - `404` `{"detail": "list_not_found"}` / `429` as usual.
- **Side effects:** revision bump and waiter notification only when items were
  created (`app/main.py:521-523`). Duplicate handling: the duplicate key is
  the casefolded text without links (or the raw text when that is empty);
  a duplicate that is **done** and has no photo is revived (`done = 0`, new
  author, `created_at`, emoji, and the sent note; the old note is kept when no
  new note is sent), an open duplicate is skipped (`app/store.py:262-268,531-584`).
- **Tests:** `tests/test_api.py::test_add_bulk_duplicates_and_limits`,
  `tests/test_store.py::test_add_items_created_and_skipped`,
  `tests/test_store.py::test_add_items_empty_raises`,
  `tests/test_store.py::test_same_text_allowed_in_two_lists`,
  `tests/test_store.py::test_revive_done_item`,
  `tests/test_store.py::test_revive_only_within_list`,
  `tests/test_store.py::test_duplicates_casefold_beyond_ascii`,
  `tests/test_store.py::test_concurrent_adds_same_text_one_wins`,
  `tests/test_api.py::test_add_item_with_photo_id`,
  `tests/test_links.py` (splitting keeps links whole), the
  `tests/test_notes.py` suite. Missing in source: `400` for an over-long bulk
  part, `400` for an over-long note over the wire.
- **Source:** `app/main.py:493-527`, `app/store.py:531-597`,
  `app/links.py:54-76`, `app/emojis.py:435-453`.

### PATCH /items/{item_id}

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** body with four optional fields: `text` (string \| null),
  `done` (bool \| null), `persist` (bool \| null), `note` (string \| null,
  same cleaning as above; only sent notes are applied, an absent note leaves
  the stored note alone — `app/main.py:188-190`). Query `base` (int,
  optional): the `rev` the client last saw; when set and different from the
  current item `rev`, `409` `{"detail": "item_changed"}` and nothing is
  written (`app/store.py:738-742`).
  No field set at all (including note) → `400` `{"detail": "nothing to change"}`
  (`app/main.py:656-659`).
  `text` set: resolved like item text; empty text on an item without photo →
  `400` `{"detail": "empty text"}` (`app/store.py:749-751`); over the limits →
  `400` `{"detail": "text too long (max 200 characters)"}`.
  `persist` on an item without photo → `400`
  `{"detail": "persist only applies to photo items"}` (`app/store.py:743-745`).
  `persist = true` on a photo item: empty text → `400`
  `{"detail": "text required to remember a photo"}`; the remembered library at
  its limit → `409` `{"detail": "photo_limit"}`; otherwise the photo becomes
  remembered with the label (`app/store.py:758-766`).
  `persist = false` on a remembered photo: the photo is un-remembered, its
  label cleared (`app/store.py:767-769`).
  Changing `text` to a value whose duplicate key is already an open item of
  the list → `409` `{"detail": "item already exists"}` (`app/store.py:781`).
- **Success:** `200` with the full item object (same shape as in `GET /list`).
- **Errors:**
  - `400` `{"detail": "nothing to change"}`.
  - `400` `{"detail": "empty text"}`.
  - `400` `{"detail": "text too long (max 200 characters)"}`.
  - `400` `{"detail": "text required to remember a photo"}`.
  - `400` `{"detail": "persist only applies to photo items"}`.
  - `404` `{"detail": "item not found"}` for an unknown item id.
  - `409` `{"detail": "item_changed"}` when `base` is stale.
  - `409` `{"detail": "photo_limit"}` when remembering would exceed the limit.
  - `409` `{"detail": "item already exists"}` on a duplicate text key.
  - `404`/`429` for the list as usual.
- **Side effects:** revision bump on every successful change; the item's `rev`
  is stamped with the new revision; waiters are notified
  (`app/store.py:705-782`, `app/main.py:667-669`).
- **Tests:** `tests/test_api.py::test_patch_delete_clear`,
  `tests/test_api.py::test_patch_item_persist`,
  `tests/test_store.py::test_update_item`,
  `tests/test_store.py::test_update_item_errors`,
  `tests/test_store.py::test_update_item_persist`,
  `tests/test_store.py::test_update_item_persist_limit`, the
  `tests/test_offline.py` suite (`base` semantics), the
  `tests/test_notes.py::test_patch_note` suite.
- **Source:** `app/main.py:647-671`, `app/store.py:705-782`.

### POST /items/{item_id}/move

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** body `{"after": <int | null>}`. `after` null moves the item to
  the front; `after` equal to the item's own id → `400`
  `{"detail": "cannot move an item after itself"}` (`app/main.py:677-679`).
- **Success:** `200` `{"ok": true, "revision": 18}`.
- **Errors:**
  - `400` `{"detail": "cannot move an item after itself"}`.
  - `404` `{"detail": "item not found"}` when the item or the `after` item is
    not in this list.
  - `404`/`429` for the list as usual.
- **Side effects:** the whole list is renumbered by position and the revision
  bumps; item `rev` values are **not** changed (an offline client's `base`
  stays valid; `app/store.py:980-998`).
- **Tests:** `tests/test_api.py::test_move_items_shared_order`,
  `tests/test_offline.py::test_move_keeps_rev`.
- **Source:** `app/main.py:673-684`, `app/store.py:980-998`.

### DELETE /items/{item_id}

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** query `base` (int, optional), same semantics as `PATCH`:
  stale `base` → `409` `{"detail": "item_changed"}`
  (`app/store.py:1008-1012`).
- **Success:** `200` `{"ok": true, "revision": 18}`.
- **Errors:**
  - `404` `{"detail": "item not found"}` for an unknown item id.
  - `409` `{"detail": "item_changed"}` when `base` is stale.
  - `404`/`429` for the list as usual.
- **Side effects:** item deleted; its photo, if any, is orphaned (see "Photos,
  remembered library and cleanup"); revision bump, waiter notification
  (`app/store.py:1000-1021`).
- **Tests:** `tests/test_api.py::test_patch_delete_clear`,
  `tests/test_store.py::test_delete_item_and_done`,
  `tests/test_offline.py::test_delete_with_base`,
  `tests/test_offline.py::test_without_base_unchanged`.
- **Source:** `app/main.py:686-697`, `app/store.py:1000-1021`.

### DELETE /items

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** query `done` (bool, default `false`). `done=false` →
  `400` `{"detail": "only done=true is supported"}` (`app/main.py:703-705`);
  a bulk delete must always be limited to done items.
- **Success:** `200` `{"ok": true, "removed": 5, "revision": 18}`.
- **Errors:**
  - `400` `{"detail": "only done=true is supported"}`.
  - `404`/`429` for the list as usual.
- **Side effects:** all done items are deleted, their photos orphaned; the
  revision bumps only when at least one item was removed, and waiters are
  notified only then (`app/store.py:1023-1037`, `app/main.py:706-709`).
- **Tests:** `tests/test_api.py::test_clear_done_orphans_and_cleanup_removes_files`,
  `tests/test_store.py::test_delete_item_and_done`.
- **Source:** `app/main.py:699-711`, `app/store.py:1023-1037`.

### POST /items/{item_id}/transfer

- **Auth:** `X-Wocheneinkauf-List` (source) and `X-Wocheneinkauf-Target-List`
  (target) headers. The source list's `writes` bucket is consumed first, then
  the target is resolved (an unknown target consumes the `not_found` bucket
  and returns `404` `{"detail": "transfer_target_not_found"}`,
  `app/main.py:303-315`) and the target's `writes` bucket is consumed.
  Transferring into the same list → `400` `{"detail": "transfer_same_list"}`
  (`app/store.py:791-793`).
- **Request:** body:
  | field | type | rule |
  |---|---|---|
  | `operation_id` | string (UUID) | client-chosen idempotency key |
  | `expected` | object | the snapshot the client last saw, see below |
  | `text` | string \| null, optional | when set, replaces the item text |
  | `persist` | bool \| null, optional | when set, overrides the photo's remembered state in the target |
  | `note` | string \| null, optional | when set, replaces the note; when absent the note is carried over unchanged |

  `expected` snapshot keys: `id`, `text`, `emoji` (null allowed), `created_at`,
  `author` (null allowed), `done`, `photo` (null or `{id, name, thumb}`),
  `note` (optional: older clients may omit it; when omitted the note is not
  compared). The item must match the snapshot in every compared field except
  derived ones (`link`, `rev`), else `409` `{"detail": "transfer_changed"}`
  (`app/store.py:233-239,816-823`).
  With `text`: empty text on an item without photo → `400`
  `{"detail": "empty text"}`; over the limits → `400`
  `{"detail": "text too long (max 200 characters)"}`.
  `persist` on an item without photo → `400`
  `{"detail": "persist only applies to photo items"}`.
  Photo items: remembered (explicitly via `persist=true` or because the
  source photo is remembered) and empty text → `400`
  `{"detail": "text required to remember a photo"}`; remembered and the
  target library at its limit → `409` `{"detail": "photo_limit"}`.
  A duplicate text key in the target → `409` `{"detail": "transfer_duplicate"}`.
- **Success:** `200`
  ```json
  {
    "operation_id": "1b4e28ba-2fa1-11d2-883f-0016d3cca427",
    "item": {<final item in the target>},
    "revision": 12,
    "target_revision": 7
  }
  ```
  Retrying the exact same request (same `operation_id`, source, target, item
  and body) replays the stored result without writing anything
  (`app/store.py:804-815`). The same `operation_id` with a different request
  → `409` `{"detail": "transfer_changed"}`; used on a different route or
  item → `404` `{"detail": "transfer_not_found"}`; on a receipt already
  undone → `409` `{"detail": "transfer_changed"}` (`app/store.py:804-815`).
- **Errors:**
  - `400` `{"detail": "transfer_same_list"}` (same source and target).
  - `400` `{"detail": "empty text"}`.
  - `400` `{"detail": "text too long (max 200 characters)"}`.
  - `400` `{"detail": "text required to remember a photo"}`.
  - `400` `{"detail": "persist only applies to photo items"}`.
  - `404` `{"detail": "transfer_target_not_found"}` (unknown target code).
  - `404` `{"detail": "transfer_not_found"}` (receipt replay on a different
    route or item).
  - `404` `{"detail": "item not found"}` (item not in the source).
  - `409` `{"detail": "transfer_changed"}` (snapshot mismatch or changed
    replay).
  - `409` `{"detail": "transfer_duplicate"}`.
  - `409` `{"detail": "photo_limit"}`.
  - `404`/`429` for either list as usual.
- **Side effects:** one transaction moves the item into the target at the end
  position and bumps **both** lists' revisions; the item is stamped with the
  target revision. Photo items: the photo files are copied to a new
  UUID-named file in the target directory (the thumbnail is copied too when
  it exists; the source files are never modified); the copy happens inside
  the transaction, and on any failure the copied files are removed again
  unless the database keeps a row for them (a file that cannot be verified is
  logged and cleaned up later; `app/store.py:851-874`). The source photo, if
  any, is orphaned but protected from cleanup until the receipt's creation
  time plus one hour, so an undo can restore it. A receipt row
  (`item_transfers`) is stored for one hour. Waiters of both lists are
  notified (`app/main.py:472-477`).
- **Tests:** the `tests/test_transfers.py` suite:
  `test_transfer_preserves_identity_metadata_done_and_undo_restores_edit`,
  `test_duplicate_target_does_not_edit_or_remove_source`,
  `test_stale_editor_does_not_overwrite_another_clients_change`,
  `test_retry_and_undo_are_idempotent`,
  `test_both_codes_required_and_same_list_rejected`,
  `test_photo_copy_keeps_source_library_and_shared_photo_and_undo`,
  `test_receipt_cannot_be_used_with_another_destination`,
  `test_copy_failure_rolls_back_database_and_new_files`,
  `test_migration_preserves_lists_from_released_schema`,
  `test_native_client_may_omit_null_snapshot_fields`,
  `test_cancellation_reported_after_commit_does_not_delete_committed_photo`,
  `test_original_photo_remains_available_if_orphaned_later`, plus
  `tests/test_notes.py::test_transfer_keeps_and_edits_the_note_and_undo_restores_it`,
  `tests/test_notes.py::test_transfer_snapshot_without_note_from_older_clients`,
  `tests/test_notes.py::test_transfer_snapshot_with_a_stale_note_is_rejected`.
- **Source:** `app/main.py:461-480`, `app/store.py:784-919`.

### POST /items/{item_id}/transfer/undo

- **Auth:** same two headers as the transfer (the original source list and
  the target list); both `writes` buckets apply as for the transfer.
- **Request:** body `{"operation_id": "<uuid>"}`.
- **Success:** `200` `{"ok": true}`. Repeating an undo after it succeeded
  returns `{"ok": true}` again without changes (`app/store.py:932-935`).
- **Errors:**
  - `404` `{"detail": "transfer_not_found"}` when no receipt exists for this
    operation, source, target and item (`app/store.py:925-931`).
  - `409` `{"detail": "transfer_expired"}` when more than one hour passed
    since the transfer (`app/store.py:932-934`).
  - `409` `{"detail": "transfer_changed"}` when the item in the target no
    longer matches the stored result, the photo's remembered state changed,
    or the source photo is no longer restorable (`app/store.py:937-961`).
  - `409` `{"detail": "transfer_duplicate"}` when the source slot is occupied
    by another item (`app/store.py:955-958`).
  - `404`/`429` for either list as usual.
- **Side effects:** the item returns to the source list at its original
  position with its original text, emoji, `created_at`, author, `done` and
  photo link (the current note is kept); the target photo is un-remembered
  when no item references it any more (a shared library photo that other
  items still use stays remembered); the source photo is un-orphaned; both
  revisions bump and the item is stamped in the source; the receipt is marked
  undone; waiters of both lists are notified (`app/store.py:921-978`,
  `app/main.py:482-491`).
- **Tests:** `tests/test_transfers.py::test_retry_and_undo_are_idempotent`,
  `tests/test_transfers.py::test_undo_does_not_overwrite_target_edits`,
  `tests/test_transfers.py::test_undo_restores_the_original_position`,
  `tests/test_transfers.py::test_undo_restores_order_after_an_earlier_transfer_left_a_gap`,
  `tests/test_transfers.py::test_expired_receipt_rejects_undo_and_is_cleaned`,
  `tests/test_transfers.py::test_photo_copy_keeps_source_library_and_shared_photo_and_undo`,
  `tests/test_api.py::test_undo_unorphans_the_photo`,
  `tests/test_notes.py::test_transfer_keeps_and_edits_the_note_and_undo_restores_it`.
- **Source:** `app/main.py:482-491`, `app/store.py:921-978`.

### POST /photos

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket and
  the `photos` bucket (both keyed by list id, in that order; the `photos`
  check happens before the body is read).
- **Request:** the **raw JPEG body** (no multipart), at most 5 MiB
  (`WOCHENEINKAUF_MAX_IMAGE_BYTES` is not a setting; the limit is the
  `MAX_IMAGE_BYTES = 5 * 1024 * 1024` constant, `app/config.py:11`). Query
  parameters: `persist` (bool, default `false`), `text` (string, default
  `""`), `author` (string \| null, truncated to 40, empty → null),
  `note` (string \| null, cleaned as everywhere).
  Over the size limit (declared `Content-Length` or streamed total) →
  `413` `{"detail": "image too large"}`; the body must start with the JPEG
  SOI signature `FF D8 FF`, else `415` `{"detail": "JPEG expected"}`
  (`app/main.py:234-251`). PHP only: PHP drops a body over `post_max_size`
  before the application reads it, so the port refuses it by its declared
  `Content-Length` with the same `413` (`src/Http/PhpBodyLimit.php`).
  The server takes the image **as it comes**: it
  checks only the size and the JPEG signature, it strips no metadata and
  creates **no thumbnail** (the docstring is explicit; `app/main.py:529-537`).
  Empty `text` is allowed unless `persist=true`, which requires a caption:
  `400` `{"detail": "text required to remember a photo"}`
  (`app/main.py:549-552`). Caption length rules → `400`
  `{"detail": "text too long (max 200 characters)"}`.
- **Success:** `200` (not `201`, deliberately: an existing photo may be
  re-added and the item created is the primary result)
  ```json
  {"created": [<item>], "skipped": 0, "revision": 18, "photo_limit_reached": false}
  ```
  `photo_limit_reached` is `true` when `persist=true` but the remembered
  library already holds `WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS` photos (0 =
  no limit): the item is still created, the photo is just not remembered.
- **Errors:**
  - `400` `{"detail": "text required to remember a photo"}`.
  - `400` `{"detail": "text too long (max 200 characters)"}`.
  - `400` `{"detail": "note too long (max 1000 characters)"}`.
  - `413` `{"detail": "image too large"}`.
  - `415` `{"detail": "JPEG expected"}`.
  - `429` `{"detail": "rate_limited"}` for the `writes` or `photos` bucket.
  - `404`/`429` for the list as usual.
- **Side effects:** the JPEG is written to the list's image directory under a
  fresh UUID name (`<32 hex>.jpg`), then the photo row and item are inserted
  in one transaction; when the database write fails, the file is removed
  again (rollback; `app/main.py:556-561`). The revision bumps, the item is
  stamped, and waiters are notified. Remembered photos appear in `GET /list`
  under `photos`.
- **Tests:** `tests/test_api.py::test_photos`,
  `tests/test_api.py::test_upload_persist_and_limit`,
  `tests/test_api.py::test_photo_endpoints_isolated`,
  `tests/test_api.py::test_typed_emoji_survives_reuse_and_rename`,
  `tests/test_store.py::test_add_photo_persist_and_limit`,
  `tests/test_store.py::test_schema_photos_table`,
  `tests/test_store.py::test_invalid_image_name_rejected`,
  `tests/test_cli.py::test_photo_round_trip`,
  `tests/test_cli.py::test_photo_rejects_non_jpeg`,
  `tests/test_cli.py::test_item_label_marks_photos` (the CLI strips metadata
  **before** uploading; the server does not). Missing in source: the `413`
  and `415` responses over the wire.
- **Source:** `app/main.py:529-570`, `app/store.py:634-672`,
  `app/store.py:586-597`, `app/config.py:11`.

### PUT /photos/{photo_id}/thumb

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** the raw JPEG body of the thumbnail, at most 200 KiB
  (`MAX_THUMB_BYTES`, `app/config.py:13`), same `413`/`415` checks as
  `POST /photos`.
- **Success:** `200` `{"ok": true, "revision": 18}`.
- **Errors:**
  - `404` `{"detail": "photo not found"}` when the photo is unknown in this
    list **or orphaned** (a thumbnail for an orphaned photo is refused;
    `app/store.py:1053-1058`).
  - `409` `{"detail": "thumbnail exists"}` when the photo already has one
    (`app/store.py:1059-1060`).
  - `413` `{"detail": "image too large"}`, `415` `{"detail": "JPEG expected"}`.
  - `404`/`429` for the list as usual.
- **Side effects:** the row is marked `has_thumb = 1` and the revision bumped
  inside the transaction, then the uploaded file is moved into place; when
  the move fails, the database change rolls back and the temporary file is
  removed (`app/store.py:1039-1065`, `app/main.py:572-592`). Waiters are
  notified.
- **Tests:** `tests/test_api.py::test_thumbnail`,
  `tests/test_api.py::test_thumbnail_for_orphaned_photo_is_refused`,
  `tests/test_api.py::test_thumbnail_move_failure_leaves_no_thumb`,
  `tests/test_store.py::test_set_thumb`,
  `tests/test_store.py::test_set_thumb_refuses_orphaned_photos`,
  `tests/test_store.py::test_set_thumb_places_the_file_inside_the_transaction`.
  Missing in source: the `413`/`415`/`409` responses over the wire.
- **Source:** `app/main.py:572-592`, `app/store.py:1039-1065`,
  `app/config.py:13`.

### PATCH /photos/{photo_id}

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** body `{"label": "<string>"}`. Normalised; empty or longer than
  200 characters → `400` `{"detail": "label must be 1-200 characters"}`
  (`app/main.py:601-605`). The label is resolved like item text: a typed
  emoji wins, else the automatic one; it is stored as emoji + text
  (`app/main.py:603-604`).
- **Success:** `200`
  ```json
  {"photo": {"id": 3, "name": "9f1c....jpg", "label": "🥛 Milch",
             "thumb": false, "created_at": 1733000000}, "revision": 18}
  ```
- **Errors:**
  - `400` `{"detail": "label must be 1-200 characters"}`.
  - `404` `{"detail": "photo not found"}` when the photo is unknown in this
    list or not remembered (only remembered photos have a label;
    `app/store.py:1088-1092`).
  - `404`/`429` for the list as usual.
- **Side effects:** every item referencing the photo gets the new text, emoji
  and a fresh `rev` stamp; revision bump; waiter notification
  (`app/store.py:1078-1102`).
- **Tests:** `tests/test_api.py::test_rename_photo`,
  `tests/test_store.py::test_rename_photo`,
  `tests/test_store.py::test_label_keeps_the_emoji_for_reuse`.
- **Source:** `app/main.py:594-611`, `app/store.py:1078-1102`.

### DELETE /photos/{photo_id}

- **Auth:** `X-Wocheneinkauf-List` header; consumes the `writes` bucket.
- **Request:** none.
- **Success:** `200` `{"ok": true, "revision": 18}`.
- **Errors:**
  - `404` `{"detail": "photo not found"}` when the photo is unknown in this
    list or not remembered (`app/store.py:1110-1114`).
  - `404`/`429` for the list as usual.
- **Side effects:** the photo is un-remembered (`persistent = 0`, label
  cleared); it keeps serving items that still reference it. When no item
  references it any more, it is orphaned (`orphaned_at = now`). Revision
  bump, waiter notification (`app/store.py:1104-1118`).
- **Tests:** `tests/test_api.py::test_forget_photo`,
  `tests/test_store.py::test_forget_photo`.
- **Source:** `app/main.py:613-621`, `app/store.py:1104-1118`.

### GET /images/{name}

- **Auth:** `X-Wocheneinkauf-List` header. `name` must match
  `^[0-9a-f]{32}\.jpg$` and belong to a photo row of this list; anything
  else → `404` `{"detail": "image not found"}` (`app/store.py:63,1067-1076`).
- **Request:** query `size` = `full` (default) or `thumb`; any other value →
  `400` `{"detail": "size must be full or thumb"}` (`app/main.py:628-630`).
- **Success:** `200` `image/jpeg` with `Cache-Control: no-store`. `thumb`
  serves the thumbnail file when the row has one and the file exists,
  otherwise the full image (`app/main.py:631-640`). Starlette's `FileResponse`
  sends the file (`app/main.py:643`; checked with Starlette 1.10.0), so the
  response carries `ETag`, `Last-Modified` and `Accept-Ranges: bytes`, a
  `Range` header gets `206` (one part or `multipart/byteranges`) or `416`,
  and `If-None-Match` and `If-Modified-Since` are ignored, so the file is
  sent again with `200` (`src/Photo/ImageResponse.php:11-21`,
  `tests/Api/ImageConditionalTest.php:45-197`).
- **Headers:** PHP only: `X-Content-Type-Options: nosniff` on every response
  that sends image bytes or answers a `Range` request: `200`, `206`, `400`
  and `416` (difference 16).
- **Errors:**
  - `400` `{"detail": "size must be full or thumb"}`.
  - `404` `{"detail": "image not found"}` for an unknown name or a file
    missing on disk.
  - `404`/`429` for the list as usual.
- **Side effects:** last-access touch (at most hourly).
- **Tests:** `tests/test_api.py::test_photos`,
  `tests/test_api.py::test_thumbnail`. Missing in source: the `400` for an
  invalid `size` value.
- **Source:** `app/main.py:623-645`, `app/store.py:1067-1076`.

### GET /events

- **Auth:** `X-Wocheneinkauf-List` header.
- **Request:** query `since` (int, default `0`): the revision the client
  already knows.
- **Success:** `200` `{"revision": 18}` where `revision > since`, or the
  current revision when `WOCHENEINKAUF_LONG_POLL_SECONDS` (default 25) pass
  without a change. The waiter registers **before** reading the revision, so
  a change between the client's last read and the registration is never lost
  (`app/notifier.py:20-58`).
- **Errors:**
  - `404` `{"detail": "list_not_found"}` when the list is deleted by cleanup
    while waiting (the waiter is woken, re-reads and finds no list;
    `app/notifier.py:20-58`, `app/main.py:713-725`).
  - `404`/`429` for an unknown code as usual.
  - PHP only: `429` `{"detail": "rate_limited"}` with `Retry-After` when a cap
    on open long polls is taken (difference 13).
- **Side effects:** last-access touch; waiters are notified by every
  revision-bumping write of this list.
- **Tests:** `tests/test_api.py::test_events_immediate_wake_and_timeout`,
  `tests/test_api.py::test_events_404_when_list_removed_by_cleanup`,
  `tests/test_api.py::test_photo_changes_wake_long_polls`, the
  `tests/test_notifier.py` suite.
- **Source:** `app/main.py:713-725`, `app/notifier.py:12-61`.

### Web client: GET / and static assets

- **Auth:** none.
- **Request:** none.
- **Success:** with a prefix `P`, `GET P` redirects with `308` to `P/`
  (`app/webclient.py:40-44`). `GET P/` serves the built `index.html` with the
  placeholder `__WOCHENEINKAUF_POLL_SECONDS__` replaced by the configured
  `long_poll_seconds` (`app/webclient.py:24-38`). Static assets are served
  from the web build directory only.
- **Errors:**
  - `503` with HTML body
    `<h1>Wocheneinkauf</h1><p>Webclient nicht gebaut / Web client not built. Run npm ci and npm run build in web/.</p>`
    when the web build is missing (`app/webclient.py:28-32`).
  - `404` for anything else: paths outside the web directory, dotfiles
    (`resource.startswith(".")`), and `index.html` as a resource
    (`app/webclient.py:47-61`).
- **Side effects:** the web shell (its `503` page included) and every served
  asset carry a strict Content-Security-Policy,
  `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff` and
  `Cache-Control: no-cache`; hashed asset filenames
  (pattern `-<8 hex chars>.`) additionally get
  `Cache-Control: public, max-age=31536000, immutable`
  (`app/webclient.py:10-20,28-32,38,57-60`). The `404` of the catch-all route
  is raised as a plain `HTTPException` (`app/webclient.py:56`), so it carries
  neither the security headers nor a `Cache-Control` header.
  A middleware forces `Cache-Control: no-store` on API-looking requests: any
  request with an `X-Wocheneinkauf-List` header, and any path whose first
  segment after the prefix is `lists`, `list`, `items`, `photos`, `images` or
  `events` (`app/webclient.py:63-70`). The web routes are registered after
  the API routes, so API paths win (`app/main.py:808-810`).
- **Tests:** `tests/test_api.py::test_landing_page`,
  `tests/test_api.py::test_landing_escapes_api_url`,
  `tests/test_webclient.py::test_web_shell_and_api`,
  `tests/test_webclient.py::test_prefix_and_missing_build`,
  `tests/test_webclient.py::test_private_responses_are_not_cached`,
  `tests/test_webclient.py::test_shell_supplies_actual_poll_interval`.
- **Source:** `app/webclient.py:6-70`, `app/main.py:808-810`.

## Cross-cutting normative semantics

### Configuration and startup

Every setting comes from the environment with the `WOCHENEINKAUF_` prefix
(`app/config.py:7,80-120`). All values are read at startup; changing them
needs a restart.

| Variable | Default | Rule |
|---|---|---|
| `WOCHENEINKAUF_DB_PATH` | `/data/wocheneinkauf.db` | SQLite file path |
| `WOCHENEINKAUF_IMAGES_DIR` | `<db parent>/images` | photo directory |
| `WOCHENEINKAUF_API_PREFIX` | empty | normalised to `/segment` or empty, no trailing slash (`app/config.py:75-77`) |
| `WOCHENEINKAUF_API_URL` | empty | `null` in `GET /info` when unset, otherwise the value with the trailing slash stripped (`app/config.py:59-61`) |
| `WOCHENEINKAUF_SHARE_URL` | empty | `null` in `GET /info` when unset, otherwise the value with the trailing slash stripped |
| `WOCHENEINKAUF_LONG_POLL_SECONDS` | `25` | integer ≥ 1 |
| `WOCHENEINKAUF_EVENTS_PER_LIST` | `4` | PHP only: long polls waiting at once per list before `429`; 0 disables the cap |
| `WOCHENEINKAUF_EVENTS_TOTAL` | `0` | PHP only: long polls waiting at once over all lists before `429`; 0 disables the cap |
| `WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES` | `60` | integer ≥ 1 |
| `WOCHENEINKAUF_CLEANUP_EMPTY_DAYS` | `30` | 0 disables the rule |
| `WOCHENEINKAUF_CLEANUP_IDLE_DAYS` | `90` | 0 disables the rule |
| `WOCHENEINKAUF_RATE_CREATE_PER_HOUR` | `10` | 0 disables |
| `WOCHENEINKAUF_RATE_CREATE_PER_DAY` | `30` | 0 disables |
| `WOCHENEINKAUF_RATE_WRITES_PER_MINUTE` | `120` | 0 disables |
| `WOCHENEINKAUF_RATE_PHOTOS_PER_HOUR` | `30` | 0 disables |
| `WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE` | `30` | 0 disables |
| `WOCHENEINKAUF_RATE_BUNDLES_PER_HOUR` | `30` | 0 disables |
| `WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS` | `0` | remembered-photo limit per list; 0 = unlimited |
| `WOCHENEINKAUF_PHOTO_GRACE_MINUTES` | `60` | orphan grace before file deletion |
| `WOCHENEINKAUF_BUNDLE_DAYS` | `7` | bundle lifetime, integer ≥ 1 |
| `WOCHENEINKAUF_PRIVACY` | `on` | `on`/`off` (case-insensitive); anything else is a configuration error |
| `WOCHENEINKAUF_OPERATOR` | unset | required when privacy is on |
| `WOCHENEINKAUF_CONTACT` | unset | required when privacy is on |
| `WOCHENEINKAUF_PRIVACY_FILE` | unset | custom Markdown template (with placeholders) replacing the bundled text |

Validation failures are configuration errors: integers must be ASCII digits
(anything else is rejected with
`<key> must be an integer >= <minimum>, got <raw>`; `app/config.py:64-72`),
privacy values other than `on`/`off` are rejected, and `PRIVACY=on` without
`OPERATOR` and `CONTACT` stops startup with
`privacy notice is on: set WOCHENEINKAUF_OPERATOR and WOCHENEINKAUF_CONTACT ... or disable the notice with WOCHENEINKAUF_PRIVACY=off`
(`app/config.py:80-120`). On any `ConfigError` the process exits with
`wocheneinkauf: configuration error: <message>` (`app/main.py:824-839`).

At startup the store opens the database with WAL mode, a 5 s busy timeout and
foreign keys on (`app/store.py:286-295`). The data and image directories must
be writable, else startup stops with
`<dir> is not writable for this process (uid <n>): chown <n>:<g> the directory mounted there`
(`app/store.py:380-424`). Schema migrations run in order; before applying
pending migrations from a non-zero version, a backup is written
(`VACUUM INTO` a timestamped file) and a backup file that already exists
stops startup without migrating (`app/store.py:362-378`). A database whose
schema is newer than the server stops startup (`app/store.py:380-424`).
Startup also launches the cleanup loop (runs once immediately, then every
`WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES`) and the rate-limit bucket pruner
(every 60 s; `app/cleanup.py:44-57`, `app/main.py:727-731,733-763`).

### Codes and authentication

- A list code is 26 characters over
  `0123456789abcdefghjkmnpqrstvwxyz` (Crockford-style, no `i`, `l`, `o`, `u`).
  Generation draws 128 random bits, shifts them left by two and maps 5-bit
  groups to the alphabet; the canonical form groups digits 4-4-4-4-4-4-2 with
  hyphens (`app/codes.py:14-29,39-42`).
- Normalisation accepts any case, arbitrary whitespace and hyphens, and maps
  the confusables `o→0`, `i→1`, `l→1`; the result must be exactly 26 alphabet
  characters, anything else is invalid and treated as absent
  (`app/codes.py:31-37`).
- Only `sha256(normalised_code)` is stored or compared (`app/codes.py:44-46`,
  `app/store.py:427-436,439-447`). The clear code leaves the server in the
  `POST /lists` response only.
- The client address for rate limiting is the request's client host after
  `ip_key`: IPv4 stays as-is, an IPv4-mapped IPv6 address becomes the mapped
  IPv4, a real IPv6 address is reduced to its `/64` network, and a non-IP
  value passes through unchanged (`app/ratelimit.py:64-79`). The address is
  never logged (`app/main.py:223-226`). Behind a proxy the server must be
  told to trust the proxy's `X-Forwarded-For` (`uvicorn --proxy-headers` with
  `FORWARDED_ALLOW_IPS` naming the trusted proxies); there is no application
  setting for it.

### Normalization, emojis, links and duplicates

- `normalize`: whitespace runs collapse to a single space, outer whitespace is
  stripped (`app/main.py:155-156`).
- Author: `normalize(raw or "")[:40] or None` — truncated at 40 characters,
  empty becomes null (`app/main.py:159-160`).
- Note: CRLF and CR become LF, outer whitespace is stripped, more than 1000
  characters → `400` `{"detail": "note too long (max 1000 characters)"}`,
  empty becomes null (`app/main.py:178-185`).
- Item/caption text: `(text, emoji) = resolve(normalize(raw))`, a blank input
  stays `("", null)` (`app/main.py:193-195`). Length: the text with links
  removed must be at most 200 characters and the raw text at most 4000, else
  `400` `{"detail": "text too long (max 200 characters)"}`
  (`app/main.py:170-175`).
- Bulk splitting: commas, semicolons and newlines split, but **not inside
  links**; empty parts are dropped; at most 50 items per request
  (`app/links.py:64-76`, `app/main.py:163-167`).
- Emoji resolution order (`app/emojis.py:1-12,435-453`): a typed emoji
  anywhere in the text wins (handles skin tones, VS16 and ZWJ sequences;
  `app/emojis.py:380-409`). Otherwise: exact word match (case-insensitive,
  umlaut-less, simple plural/stem variants), then per word of multi-word
  items (last word first), then compound words ending in a known word, then
  typos with edit distance 1 (2 for long words) — only when every equally
  close word maps to the same emoji — and finally the fallback category words
  (e.g. Whisky → tumbler glass). Everything else stays without an emoji.
  Words inside links are skipped for the lookup (`app/emojis.py:443-453`).
- Links: `http://`/`https://` links are recognised with trailing punctuation
  and unbalanced brackets trimmed (`app/links.py:16-31`); the item's `link`
  is the first link of the note, else of the text (`app/links.py:43-52`).
- Duplicates: the duplicate key is the casefolded text with links removed
  (or the raw text when that is empty; `app/store.py:262-268`), unique per
  list for items without a photo. An open duplicate is skipped on add; a
  **done** duplicate without photo is revived: `done = 0`, new author,
  `created_at` and emoji, note from the request when one was sent
  (`app/store.py:531-584`). Editing text into a duplicate key →
  `409` `{"detail": "item already exists"}` (`app/store.py:781`).

### Revisions

- Every list has a `revision` counter, starting at 0, bumped by exactly 1 for
  each write that changes list content (`app/store.py:328-334`). Reads and
  last-access touches never bump it.
- Every item has `rev`, the revision value that created or last changed it
  (`app/store.py:336-342`). Moving an item renumbers the list and bumps the
  list revision but leaves item `rev` values alone (`app/store.py:980-998`).
- Offline writes pass the `rev` they saw as `base`; a mismatch →
  `409` `{"detail": "item_changed"}` and nothing is written
  (`app/store.py:705-782,1000-1021`).
- `GET /list` returns one consistent snapshot (revision, items, photos)
  (`app/store.py:492-508`). `GET /events` long-polls for the next revision.

### Photos, remembered library and cleanup

- Every uploaded photo row has a `persistent` flag: `1` = remembered (visible
  in `GET /list` `photos`, has a label, can be renamed/forgotten),
  `0` = not remembered (only reachable through the items that use it).
  Remembered photos are capped by `WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS` per
  list (0 = unlimited; `app/store.py:606-614`).
- Uploads: the server takes the image as it comes — size and JPEG signature
  checks only, no metadata stripping, no resizing, no thumbnail
  (`app/main.py:529-537`). The CLI strips metadata client-side before upload.
  The thumbnail arrives only through `PUT /photos/{id}/thumb`.
- Over the limit: `POST /photos` with `persist=true` still creates the item
  and reports `photo_limit_reached: true`; `PATCH /items/{id}` with
  `persist=true` and a transfer that would remember a photo fail with
  `409` `{"detail": "photo_limit"}` (`app/store.py:606-614,758-766,846-851`).
- Orphaning: when a photo loses its last referencing item (delete item,
  clear done, transfer away, forget), it gets `orphaned_at = now` — but only
  while no item references it and it is not remembered
  (`app/store.py:616-632`). A photo orphaned by a transfer is protected until
  the transfer receipt's creation time plus one hour, so an undo can restore
  it (`app/store.py:897-899,921-978`).
- Cleanup (every `WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES`, and once at
  startup): expired transfer receipts (> 1 h) and expired bundles are deleted
  (`app/store.py:1120-1148`); lists are deleted by the configured rules —
  empty lists whose `last_access_at` is older than
  `WOCHENEINKAUF_CLEANUP_EMPTY_DAYS` days, non-empty lists idle for
  `WOCHENEINKAUF_CLEANUP_IDLE_DAYS` days, both re-checked inside the
  transaction, and only when the day value is positive (0 disables the rule;
  `app/store.py:1120-1148`). Orphaned photos are deleted when
  `orphaned_at` is older than `now - WOCHENEINKAUF_PHOTO_GRACE_MINUTES`
  minutes and still unused (`app/store.py:1150-1166`). Files and directories
  are removed **after** the database commit (`app/cleanup.py:22-42`), so a
  crash in between leaves a file without a row, never a row pointing at a
  missing file. Waiters of a deleted list are notified and answer
  `404` `{"detail": "list_not_found"}` (`app/cleanup.py:22-42`). Cleanup logs
  counts only, never names or codes (`app/cleanup.py:22-57`).
- Last access: every request with a valid list code touches `last_access_at`,
  throttled to once per hour (`app/store.py:483-489`).

### Transfers and receipts

- The expected snapshot fields are `id`, `text`, `emoji`, `created_at`,
  `author`, `done`, `photo {id, name, thumb}` and `note`; `link` and `rev`
  are derived and never compared, and `note` is compared only when the client
  sent it (older clients omit it; `app/store.py:233-239`, `app/main.py:123-142`).
- One transaction moves the item to the end of the target list, bumps both
  revisions and stores a receipt keyed by `operation_id`
  (`app/store.py:784-919`). Replaying the identical request returns the stored
  result without writing; any deviation →
  `409` `{"detail": "transfer_changed"}`; the same `operation_id` on a
  different route or item → `404` `{"detail": "transfer_not_found"}`.
- Photo copy: files are copied to a fresh UUID name in the target directory
  (full image, plus thumbnail when present) **inside** the transaction; the
  source files are never modified. A failure rolls the database back and
  removes the newly copied files, except files the committed rows still
  reference; an unreadable file is logged and cleaned up later
  (`app/store.py:851-874`).
- Undo within one hour restores the item to its original position with its
  original text, emoji, `created_at`, author, `done` and photo link; it fails
  with `409` `{"detail": "transfer_expired"}` after the hour,
  `409` `{"detail": "transfer_changed"}` when the target item or photo state
  changed since, `409` `{"detail": "transfer_duplicate"}` when the source
  slot is taken, `404` `{"detail": "transfer_not_found"}` when no receipt
  exists (`app/store.py:921-978`). Receipts are pruned after the hour
  (`app/store.py:1120-1148`).

### Bundles

- A bundle token is a generated 26-character code, ungrouped
  (`app/bundles.py:22-24`). The payload is the JSON list of normalised codes
  XORed with a SHAKE-256 keystream derived from the token
  (`app/bundles.py:32-43`); the row is keyed by `sha256("wocheneinkauf-bundle-id:" + token)`
  and holds `created_at` and `expires_at = created_at + WOCHENEINKAUF_BUNDLE_DAYS`
  days (`app/bundles.py:27-29`, `app/store.py:462-470`). Neither the codes
  nor the token are stored in clear.
- Creation needs 2-20 distinct existing codes; reading resolves codes against
  currently existing lists and drops deleted ones; an empty result is
  `404` `{"detail": "bundle_not_found"}` (`app/main.py:384-441`).
  `GET /bundle` does not touch list `last_access_at`.

### Rate limits and client address

- Token-bucket algorithm: each `(bucket, key)` pair holds tokens that refill
  continuously at `limit / period` per second up to `limit`
  (`app/ratelimit.py:21-41`). `hit` takes a token and returns `None`, or
  returns the wait time `(1 - tokens) / rate` without taking anything when
  the bucket is empty; `peek` does the same without consuming
  (`app/ratelimit.py:21-52`). A `limit` of 0 disables the bucket.
  Denied requests answer `429` `{"detail": "rate_limited"}` with
  `Retry-After: ceil(retry_after)` seconds, at least 1
  (`app/main.py:207-212`). Buckets that refilled completely are pruned
  periodically (`app/ratelimit.py:54-61`).
- Buckets:
  | bucket | key | period | default | consumed by |
  |---|---|---|---|---|
  | `create_hour` | client IP | 1 h | 10 | `POST /lists` (peek, then hit) |
  | `create_day` | client IP | 24 h | 30 | `POST /lists` (peek, then hit) |
  | `bundles` | client IP | 1 h | 30 | `POST /bundles` |
  | `writes` | list id | 1 min | 120 | every write route, per list (`PATCH /list`, `POST /items`, `PATCH/DELETE /items/{id}`, move, clear, transfers — both lists —, photo routes) |
  | `photos` | list id | 1 h | 30 | `POST /photos` (after `writes`, before reading the body) |
  | `not_found` | client IP | 1 min | 30 | every miss: unknown list code, unknown bundle token, unknown code in `POST /bundles` |
- `POST /lists` peeks both creation buckets before consuming either, so a
  request denied by the daily limit does not waste hourly quota
  (`app/main.py:361-369`). A miss on a known-list route consumes
  `not_found` and returns `429` or `404` (`app/main.py:265-291`). Transfers
  consume the source `writes` bucket, then resolve the target (misses count
  against `not_found`) and consume the target `writes` bucket
  (`app/main.py:293-315`).

### Privacy and web serving

- The privacy notice is Markdown rendered from a bundled or custom template
  with placeholders for the operator, contact, cleanup days, photo limits,
  API URL and bundle days (`app/privacy.py:25-43`). Unknown placeholders are
  a startup error; a `WOCHENEINKAUF_PRIVACY_FILE` that cannot be read is a
  startup error (`app/privacy.py:36-51`). With the bundled text but a
  disabled cleanup rule, startup logs a warning that the text promises
  deletion after inactivity (`app/privacy.py:54-92`).
- `GET /info` exposes `privacy: {"hash": ...}` where the hash covers all
  rendered language variants, so clients cache consistently
  (`app/privacy.py:91-92`). `GET /privacy` negotiates `de`/`en` via the
  `lang` query or `Accept-Language` (`q` values respected, `q=0` means not
  acceptable), falling back to `en`; the response is
  `text/markdown; charset=utf-8` with `Vary: Accept-Language`
  (`app/main.py:343-354`, `app/landing.py:7-24`).
- Web serving: see the "Web client" section. The web shell and the served
  assets carry the strict CSP, no-referrer, nosniff and no-cache headers; the
  bare `404` of the catch-all route carries none of them; private API
  responses are `no-store`; hashed assets are immutable for a year.
- The OpenAPI endpoints are disabled entirely (no `/docs`, no `/openapi.json`;
  `app/main.py:764-770`).

## Portability notes for PHP

The target is PHP 8.4 with Symfony 8.2 and Doctrine DBAL 4 on
MariaDB 10.11, served behind Apache with PHP-FPM. Mapping decisions:

- Every endpoint is a Symfony controller with attribute routes, the
  resource-like routes (`GET /list`, `PATCH /list`, `POST /items`, ...)
  included. The port uses no API Platform resources and no ORM entities:
  `config/routes.yaml:1-13` loads `src/Controller/` and `src/Web/`, and the store
  runs explicit SQL over Doctrine DBAL (`config/packages/doctrine.yaml:2`). The
  wire contract above decides, not the framework's preference.
- SQLite's `ON CONFLICT DO NOTHING`, partial unique index
  (`WHERE photo_id IS NULL`) and `AUTOINCREMENT` behaviour must be reproduced
  on MariaDB: a unique index on `(list_id, text_key)` filtered by
  `photo_id IS NULL`, `INSERT IGNORE`-style duplicate skipping, and ids that
  are never reused.
- Photos stay on the local filesystem (no blob storage); the image paths are
  derived from list id and the 32-hex name and validated against
  `^[0-9a-f]{32}\.jpg$` before any filesystem access.
- The web client sources are copied as-is; `index.html` keeps the
  `__WOCHENEINKAUF_POLL_SECONDS__` placeholder contract.
- API responses are JSON exactly as documented above (status codes, keys,
  `{"detail": "<key>"}` strings); `text/markdown` and `image/jpeg` responses
  keep their content types and headers.
- Swagger UI is disabled in production; `/docs.json` (the OpenAPI document of
  this spec) is exposed in development only.
- Deployment is FTP-based. While a schema migration is pending, a
  token-protected migration endpoint (`POST P/setup/migrate`,
  difference 5) runs the migrations; until they are done, the application
  answers every API request with
  `503` `{"detail": "schema_outdated"}` and `Cache-Control: no-store`, while
  the web shell and the endpoint itself stay available
  (`src/Http/SchemaGateListener.php:15-21`).
- Cleanup runs after the response, through a `kernel.terminate` listener,
  not from a long-running Python process. The time of the last pass is kept
  in the database, so the pass runs at most once per interval across all
  worker processes, and no pass runs while a migration is pending
  (`src/Cleanup/CleanupTerminateListener.php:15-27`).
- Long-poll wake-up: PHP has no in-process notifier across FPM workers, so
  `GET /events` polls the list revision in the database about once per
  second until the deadline.
  Open long polls are capped on top, because each one holds a PHP worker
  (difference 13).
- Rate limits use the port's own continuous token bucket, the algorithm of
  `app/ratelimit.py:21-52`, in `src/RateLimit/ContinuousBucketLimiter.php:38-80`.
  The bucket state lives in a Symfony cache pool over the `rate_buckets` table,
  under a key that is the salted hash of the client address
  (`config/services.yaml:95-107`, `src/RateLimit/ClientKeyHasher.php:50-54`).
  PHP-FPM workers run in parallel, so hit() takes its bucket under a MariaDB
  named lock (`src/RateLimit/BucketLock.php`); Python needs none, because
  its server is one single-threaded process.
- PHP only: with an empty `TRUSTED_PROXIES` and a request from a private
  address, the port logs one warning per PHP process, because all visitors
  then share one rate-limit bucket (`src/Http/ProxyHintListener.php`,
  `tests/Api/ProxyHintTest.php:55-99`, docs/08-deployment.md, section 1).
- Pest replaces pytest; the test names listed in this spec are the acceptance
  map for the port. The Python CLI is out of scope for the port.

### Wire rules pinned by the port's tests

The test suite of the port pins edge rules of the Python service that the
endpoint sections above do not spell out. Each rule holds for both
implementations:

- A path with a trailing slash fits the web catch-all only
  (`app/webclient.py:46-56,62-70`): `GET` answers `404` `{"detail": "Not Found"}`
  without the security headers and without `Cache-Control`, unless the first
  path section is a private one (`bundle` in the port only, difference 15);
  every other method answers `405` with
  `Allow: GET`. The router of the port would redirect to the route without the
  slash instead where that is a route (`P/healthz/`), which
  `src/Http/RouterParityListener.php:43-49` answers for
  (`tests/Api/RouterParityTest.php:51-74`).
- The route a path fits is looked up on the decoded path, as Starlette does:
  `/items%2F1` is `/items/1`, and the private sections are read from the
  decoded path too (`src/Http/MatchingRoute.php:27`,
  `src/Http/NoStoreListener.php:51`, `tests/Api/RouterParityTest.php:76-108`).
- No route of `app/main.py` lists `HEAD` (`app/main.py:321-712`), so `HEAD`
  answers `405` with an `Allow` header and an empty body
  (`src/Http/RouterParityListener.php:51-56`, `tests/Api/RouterParityTest.php:76-108`).
  Every `405` carries `Allow` with
  the methods of the first route the path fits
  (`src/Http/ApiErrorListener.php:38-44`).
- `X-HTTP-Method-Override` changes nothing, as in the Python service: the
  method of the request line decides, so a `POST` with
  `X-HTTP-Method-Override: PATCH` answers `405` where only `PATCH` is routed
  (`config/packages/framework.yaml`, `tests/Api/RouterParityTest.php:179-192`).
- The front controller in the URL is no route, as in the Python service: a
  request to `/index.php/healthz` or `/index.php` answers `404` `Not Found`
  to `GET` and `405` with `Allow: GET` to every other method, whatever is
  behind it, because only the catch-all route of `app/webclient.py:46` fits
  such a path. Apache hands the request to PHP with the path behind the
  front controller as the path info
  (`src/Http/RouterParityListener.php`, `src/Http/MatchingRoute.php`,
  `tests/Api/RouterParityTest.php`).
- A list code is normalised like `codes.normalize` (`app/codes.py:31-36`) for
  the two ways it arrives: in the text of a JSON body or URL path every
  whitespace of Python's `str.split()` is ignored and bytes that are no UTF-8
  make the code invalid; in a header, which arrives as latin-1 with one byte
  per character, NEL and NBSP count as whitespace as the single bytes `0x85`
  and `0xA0` (`src/Codes/CodeNormalizer.php:33-56`,
  `tests/Unit/CodesTest.php:90-111`).
- Responses that get no `Cache-Control` header in Python get none in the
  port: `GET /healthz` (outside the `503` of difference 17), `/info`,
  `/words`, `/privacy` and the catch-all `404` outside the private sections.
  The middleware of `app/webclient.py:62-70` adds `no-store` only to
  API-looking paths, and the port removes the `Cache-Control` value that
  Symfony computes for a response without one
  (`src/Http/FrameworkDefaultsListener.php:36,43-45`,
  `tests/Api/ResponseHeadersTest.php:48-59`). The two bundle routes answer
  `no-store` in the port only (difference 15).
- `GET P` (the prefix without trailing slash) answers `308` with an empty
  body (`app/webclient.py:40-44`, `src/Web/PrefixRedirectListener.php:35-43`,
  `tests/Api/ResponseHeadersTest.php:92-109`).
- `GET /privacy?lang[]=de` is a list value, which counts as absent, so the
  language is picked from `Accept-Language` (`app/main.py:345-347`,
  `src/Controller/PrivacyController.php:32-36`,
  `tests/Api/PrivacyTest.php:29-45`).
- A header that reaches the server as one joined value, such as
  `X-Wocheneinkauf-List: <code>, bogus`, is normalised as a whole and
  answers `404` (`app/main.py:277-285`,
  `tests/Api/AuthConformanceTest.php:224-246`).
- JSON bodies are sent as raw UTF-8 with unescaped slashes
  (`src/Http/ApiResponse.php:16`, `tests/Api/JsonEncodingTest.php:16-47`).

## Differences unavoidable in the target

Only these implementation differences are accepted; every other wire result
and state transition is identical:

1. Stateless workers: PHP-FPM keeps no state between requests, so whatever
   Python keeps in memory lives in the database of the port: the long-poll
   wake-up (difference 2), the rate-limit buckets (difference 3) and the
   cleanup schedule (difference 4).
2. Long-poll wake-up: the port polls the database revision about once per
   second instead of an in-process event, so a waiter may notice a change up
   to that interval later (`src/Events/RevisionPoller.php:17-18,36-47`).
3. Rate-limit buckets survive restarts: the port keeps them in the
   `rate_buckets` table, under a salted hash of the client address, while
   the Python buckets are in-memory and reset on restart
   (`config/services.yaml:95-107,128-132`, `src/RateLimit/ClientKeyHasher.php:50-54`).
4. Cleanup cadence: the Python server runs one cleanup loop at startup and
   then per interval. The port runs the pass after a response through
   `kernel.terminate`, at most once per interval across all worker
   processes, with the time of the last pass in a row of the `rate_buckets`
   table (`config/services.yaml:115-129`). No cron job is needed, and no pass
   runs while a migration is pending
   (`src/Cleanup/CleanupTerminateListener.php:15-27`).
5. Migrations do not run at startup. The route `POST P/setup/migrate`
   runs the pending migrations (`src/Controller/SetupController.php:38-57`),
   and while one is pending every API request answers `503`
   `{"detail": "schema_outdated"}` with `Cache-Control: no-store`; the web
   shell and the setup endpoint stay available
   (`src/Http/SchemaGateListener.php:15-21,49-58`,
   `src/Http/ApiErrorListener.php:69-72`).
6. Two routes exist only in the port: `POST P/setup/migrate`
   (difference 5) and `GET P/docs.json`, which serves
   `docs/02-openapi.yaml` as JSON in the development environment only
   (`config/routes/dev/docs.yaml:1-7`).
7. `GET /images/{name}`: the `ETag` is the MD5 of the image bytes, where
   Starlette uses the MD5 of the file's modification time and size
   (`src/Photo/ImageResponse.php:18-20,40`).
8. An integer beyond 64 bits answers `422` with the detail
   `<loc>: Unable to parse input string as an integer, exceeded maximum size`
   (`src/Http/RequestParams.php:33-38,91-104`,
   `tests/Api/LaxJsonTest.php:256-273`). Python accepts such an integer in a
   query (`GET /events` with a 23-digit `since` answers `200`) and fails
   with `500` for one in a path or a body.
9. A body with `NaN` or `Infinity`, or with bytes that are not UTF-8,
   answers `422` `{"detail": "body: JSON decode error"}`
   (`src/Http/JsonSyntaxListener.php:38-42`). Python answers `500` plain text
   `Internal Server Error` for `NaN`, `Infinity` and an escaped lone
   surrogate, and `400` `{"detail": "There was an error parsing the body"}`
   for bytes that are not UTF-8.
10. A `422` body is one string, `{"detail": "<loc>: <msg>"}`, for the first
    error only (`tests/Api/ErrorFormatTest.php:565-579`); Python sends the
    FastAPI array with every error.
11. An unhandled exception answers `500` with the JSON body
    `{"detail": "Internal Server Error"}`
    (`src/Http/ApiErrorListener.php:96-101`); Python answers the plain text
    `Internal Server Error`.
12. In the development environment every response carries
    `X-Robots-Tag: noindex`, which Symfony adds when the kernel runs with
    debug on
    (`vendor/symfony/http-kernel/EventListener/DisallowRobotsIndexingListener.php:27-32`).
13. Open long polls are capped (PHP only). Each waiting poll of `GET /events`
    holds a PHP worker, so a poll above `WOCHENEINKAUF_EVENTS_PER_LIST` per
    list or `WOCHENEINKAUF_EVENTS_TOTAL` over all lists (default 4 and 0,
    which turns the total cap off) answers `429`
    `{"detail": "rate_limited"}` at once, with a `Retry-After` of a fifth of
    `WOCHENEINKAUF_LONG_POLL_SECONDS` (5 seconds by default). The caps count
    locks in the database, so they hold across all PHP workers
    (`src/Events/EventSlots.php`, `src/Controller/EventsController.php`,
    `tests/Api/EventsTest.php:239-299`).
14. A string query parameter with bytes that are not UTF-8 answers `422`
    `{"detail": "query.<name>: Input should be a valid string"}`, the rule of
    difference 9 for bodies. Python replaces such bytes with U+FFFD and
    answers `200` (read from its libraries, not run); the port answered `500`
    for some of them (`src/Http/RequestParams.php`,
    `tests/Api/QueryStringEncodingTest.php:16-31`).
15. `POST /bundles` and `GET /bundle` send `Cache-Control: no-store` on every
    response. Python sends none there, and a bundle token reads list names
    and codes without the list header, so a stored answer would be a stored
    copy of private data (`src/Http/NoStoreListener.php`,
    `tests/Api/BundlesTest.php:288-299`).
16. The image responses of `GET /images/{name}` send
    `X-Content-Type-Options: nosniff`: `200`, `206`, `400` and `416` of a
    `Range` request (`src/Photo/ImageResponse.php`, `tests/Api/ImagesTest.php:299-320`).
17. `GET /healthz` answers `503` `{"detail": "document root must be public/"}`
    when the document root of the web server is not `public/`, so that the
    health check of a deployment fails while the server reaches the
    application through a wrong document root
    (`src/Controller/HealthzController.php`, `tests/Api/HealthTest.php:25-46`).
18. While `DEFAULT_URI` is an `https` address, every response over HTTPS
    carries `Strict-Transport-Security: max-age=31536000`. `DEFAULT_URI` is
    the variable of Symfony Router and has no `WOCHENEINKAUF_` prefix; the
    release build adds the redirect from plain HTTP for the same setting
    (`src/Http/HstsListener.php`, `tests/Api/HstsTest.php:8-39`).

## Error catalogue

Every `detail` string that can reach the wire. Origin lists the raising site
with file and line (`app/` = the Python reference implementation).

| Status | `detail` | Raised when | Origin |
|---|---|---|---|
| 400 | `empty text` | bulk add yields no item; text cleared to empty on an item without photo | `app/main.py:519`, `app/main.py:796-798`, `app/store.py:549,750,840` |
| 400 | `text required to remember a photo` | `persist=true` (upload, patch or transfer) without a caption | `app/main.py:254-255,800-802`, `app/store.py:655,761,849` |
| 400 | `persist only applies to photo items` | `persist` sent for an item without photo | `app/main.py:804-806`, `app/store.py:744,838` |
| 400 | `nothing to change` | `PATCH /items/{id}` body has no field at all | `app/main.py:656-659` |
| 400 | `cannot move an item after itself` | `after` equals the item's own id | `app/main.py:677-679` |
| 400 | `only done=true is supported` | `DELETE /items` with `done=false` | `app/main.py:703-705` |
| 400 | `name must be 1-60 characters` | list name empty or over 60 chars | `app/main.py:198-204` |
| 400 | `label must be 1-200 characters` | photo label empty or over 200 chars | `app/main.py:601-605` |
| 400 | `size must be full or thumb` | `GET /images/{name}` with another `size` | `app/main.py:628-630` |
| 400 | `text too long (max 200 characters)` | text (links removed) over 200 chars, or raw text over 4000 | `app/main.py:170-175` |
| 400 | `note too long (max 1000 characters)` | note over 1000 chars after CRLF folding and trim | `app/main.py:178-185` |
| 400 | `transfer_same_list` | transfer where source == target | `app/store.py:791-793` |
| 404 | `list_not_found` | unknown list code on a list route; list deleted by cleanup between lookup and write; unknown code inside `POST /bundles` | `app/main.py:219-220,283-285,397-399,718-720`, `app/main.py:771-777`, `app/store.py:310,499` |
| 404 | `bundle_not_found` | unknown, expired or undecryptable bundle token, or all its lists deleted | `app/main.py:215-216,434-441` |
| 404 | `item not found` | item id unknown in the list | `app/main.py:771-777`, `app/store.py:739,820,992,1010,1019` |
| 404 | `photo not found` | photo id unknown in the list, or not in the required state (remembered / not orphaned) | `app/main.py:771-777`, `app/store.py:695,1058,1092,1114` |
| 404 | `image not found` | image name not `^[0-9a-f]{32}\.jpg$`, unknown, or file missing on disk | `app/main.py:633-642`, `app/store.py:1067-1076` |
| 404 | `privacy notice disabled` | `GET /privacy` while the notice is off | `app/main.py:343-354` |
| 404 | `transfer_target_not_found` | transfer target code unknown | `app/main.py:303-315`, `app/store.py:801-803` |
| 404 | `transfer_not_found` | no receipt for this operation/source/target/item (transfer replay or undo) | `app/store.py:804-812,925-931` |
| 409 | `item already exists` | patching text into an existing open duplicate key | `app/main.py:783-785`, `app/store.py:781` |
| 409 | `thumbnail exists` | `PUT /photos/{id}/thumb` when a thumbnail is already stored | `app/main.py:783-785`, `app/store.py:1059-1060` |
| 409 | `item_changed` | stale `base` on `PATCH`/`DELETE` of an item | `app/main.py:787-790`, `app/store.py:742,1012` |
| 409 | `photo_limit` | remembering a photo would exceed `WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS` (patch or transfer) | `app/main.py:792-794`, `app/store.py:763,851` |
| 409 | `transfer_changed` | snapshot mismatch, changed replay, or changed state on undo | `app/store.py:813,823,941,947,961` |
| 409 | `transfer_duplicate` | item text collides in the target (transfer) or the source slot is taken (undo) | `app/store.py:885,957` |
| 409 | `transfer_expired` | undo more than one hour after the transfer | `app/store.py:932-934` |
| 413 | `image too large` | upload over 5 MiB (`POST /photos`) or over 200 KiB (`PUT /photos/{id}/thumb`), declared or streamed | `app/main.py:238-246` |
| 415 | `JPEG expected` | image body does not start with `FF D8 FF` | `app/main.py:248-250` |
| 422 | framework validation body | missing or wrong-typed path, query or body fields; extra fields are ignored | framework (FastAPI request models, `app/main.py:83-148`); the port answers one string (difference 10) |
| 422 | `bundle_size` | bundle with fewer than 2 or more than 20 distinct codes | `app/main.py:387-389` |
| 429 | `rate_limited` | any rate bucket denies (with `Retry-After` header) | `app/main.py:207-212,283-285,297-299,366-368,391-393,396-398,436-438,545-547` |
| 500 | `could not create list` | 3 code hash collisions on list creation | `app/main.py:377-380` |
| 500 | `could not create bundle` | 3 token hash collisions on bundle creation | `app/main.py:405-409` |
| 500 | `Internal Server Error` | any unhandled exception | framework default: plain text in Python, the JSON body `{"detail": "Internal Server Error"}` in the port (difference 11) |
| 503 | HTML page | web build missing | `app/webclient.py:28-32` |
| 503 | `schema_outdated` | PHP target only: migrations pending on a fresh deploy | portability decision, no Python origin |
| 422 | `<loc>: Input should be a valid string` | PHP target only: a string query parameter with bytes that are not UTF-8 (`POST /photos`, difference 14) | portability decision, no Python origin |
| 429 | `rate_limited` | PHP target only: a cap on open long polls of `GET /events` is taken (with `Retry-After` header, difference 13) | portability decision, no Python origin |
| 503 | `document root must be public/` | PHP target only: the web server reaches the application through a document root other than `public/` (difference 17) | portability decision, no Python origin |

## Source and test index

- `app/main.py:54-64` — limits and time constants. `app/main.py:83-150` —
  request models. `app/main.py:155-255` — normalisation, length and image
  helpers. `app/main.py:261-315` — list resolution, write guard, target
  resolution. `app/main.py:321-731` — routes and the prune loop.
  `app/main.py:733-812` — app assembly and exception handlers.
  `app/main.py:824-839` — startup failure on configuration errors.
- `app/store.py:61-77` — constants and the unused-photo rule.
  `app/store.py:87-148` — schema migrations. `app/store.py:165-205` — store
  exceptions. `app/store.py:216-274` — item/photo serialisation and duplicate
  keys. `app/store.py:277-424` — connection, transactions, revision helpers,
  backup and init. `app/store.py:427-525` — list/bundle rows, touch, snapshots.
  `app/store.py:531-782` — add/update items, photos and the remembered
  library. `app/store.py:784-978` — transfers, receipts and undo.
  `app/store.py:980-1037` — move, delete, clear done.
  `app/store.py:1039-1118` — thumbnails, photo label and forget.
  `app/store.py:1120-1202` — cleanup queries and file removal.
- `app/config.py` — all settings and their validation.
- `app/codes.py` — code alphabet, generation, normalisation, hashing.
- `app/links.py` — link recognition, note-wins rule, link-aware splitting.
- `app/emojis.py` — emoji tables, resolution order, `/words` hash.
- `app/ratelimit.py` — token buckets, peek/hit/prune, `ip_key`.
- `app/cleanup.py` — periodic cleanup loop.
- `app/bundles.py` — bundle token generation, sealing, unsealing.
- `app/notifier.py` — in-process long-poll wake-ups.
- `app/webclient.py` — web shell, asset headers, private-cache middleware.
- `app/landing.py` — `Accept-Language` picking for the privacy notice.
- `app/privacy.py` — notice templates, placeholders, hash.
- Tests: `tests/test_api.py`, `tests/test_bundles.py`, `tests/test_cleanup.py`,
  `tests/test_cli.py`, `tests/test_codes.py`, `tests/test_config.py`,
  `tests/test_emojis.py`, `tests/test_links.py`, `tests/test_notifier.py`,
  `tests/test_notes.py`, `tests/test_offline.py`, `tests/test_privacy.py`,
  `tests/test_ratelimit.py`, `tests/test_store.py`, `tests/test_transfers.py`,
  `tests/test_webclient.py`.
