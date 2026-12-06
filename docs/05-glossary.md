# Glossary

Terms of the API specification (`01-spec.md`), one line each, with the source
of the rule in the Python reference implementation.

| Term | Meaning | Source |
|---|---|---|
| API prefix (`P`) | `WOCHENEINKAUF_API_PREFIX`, normalised to `/segment` or empty; never a trailing slash | `app/config.py:75-77` |
| list | One shopping list: a name, items, photos and a revision counter | `app/store.py:87-148` |
| list code | 26-character capability key over a Crockford-style alphabet; grouped 4-4-4-4-4-4-2 | `app/codes.py:14-16,39-42` |
| code normalisation | lowercase, drop spaces/hyphens, map `o→0`, `i→1`, `l→1`; exactly 26 alphabet chars or invalid | `app/codes.py:31-37` |
| code hash | `sha256(normalised code)`; only this is stored | `app/codes.py:44-46` |
| capability authentication | knowing a list code grants read and write access; no accounts or passwords | `app/main.py:265-315` |
| item | One entry: text, emoji, created time, author, done flag, optional photo link, note | `app/store.py:216-230` |
| item `rev` | the list revision that created or last changed the item; the offline `base` value | `app/store.py:336-342` |
| `base` | query parameter on item patch/delete: the `rev` the client saw; mismatch → `409` `item_changed` | `app/store.py:738-742,1008-1012` |
| duplicate key | casefolded text without links (or the raw text when empty), unique per list for items without photo | `app/store.py:262-268` |
| revive | a done duplicate without photo is reopened on add: `done = 0`, new author, time and emoji | `app/store.py:531-584` |
| skip | an open duplicate is not added again; counted in `skipped` | `app/store.py:531-584` |
| position | integer ordering of items within a list; moves renumber the whole list | `app/store.py:980-998` |
| bulk split | commas, semicolons and newlines split item text, never inside links; empty parts dropped; max 50 | `app/links.py:64-76`, `app/main.py:163-167` |
| text length rule | links do not count against 200 chars; raw text capped at 4000 | `app/main.py:170-175` |
| author | normalised, truncated to 40 characters, empty becomes null | `app/main.py:159-160` |
| note | plain text: CRLF/CR folded to LF, trimmed, max 1000 chars, empty becomes null | `app/main.py:178-185` |
| emoji resolution | typed emoji wins; else exact word, word-by-word (last first), compound suffix, unambiguous typos, fallback categories; links are skipped | `app/emojis.py:1-12,435-453` |
| typed emoji | the first emoji the user typed anywhere in the text, kept verbatim (skin tone, ZWJ, VS16) | `app/emojis.py:380-409` |
| link | first `http(s)://` link of the note, else of the text; trailing punctuation and unbalanced brackets trimmed | `app/links.py:16-52` |
| words hash | first 16 hex chars of the SHA-256 of the canonical word list JSON; published in `GET /info` and `GET /words` | `app/emojis.py:417-432` |
| revision | per-list counter, +1 for each write that changes content; reads and touches never bump it | `app/store.py:328-334` |
| long poll | `GET /events?since=n` waits until the revision passes `n` or the timeout (`long_poll_seconds`) | `app/main.py:713-725`, `app/notifier.py:20-58` |
| notifier | in-process wake-up: registers before reading the revision, so no change is lost; per-list events | `app/notifier.py:12-61` |
| last access touch | every request with a valid code refreshes `last_access_at`, throttled to once per hour | `app/store.py:483-489` |
| photo | uploaded JPEG row; identified by its 32-hex file name; served under `/images/{name}` | `app/store.py:63-77,1067-1076` |
| JPEG check | body must start with `FF D8 FF` (415 otherwise) and stay under the size limit (413); no metadata stripping, no thumbnail on upload | `app/main.py:234-251,529-537` |
| thumbnail | second JPEG per photo, uploaded via `PUT /photos/{id}/thumb`, max 200 KiB, one per photo | `app/main.py:572-592`, `app/store.py:1039-1065` |
| remembered photo | `persistent = 1`: listed under `photos`, has a label, renameable, forgettable | `app/store.py:242-250,492-508` |
| library limit | `WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS` per list (0 = unlimited); uploads report `photo_limit_reached`, patch/transfer answer `409` `photo_limit` | `app/store.py:606-614` |
| label | the remembered photo's caption, stored as emoji + text; a rename updates every referencing item | `app/store.py:1078-1102` |
| orphaned photo | no item references it and it is not remembered; `orphaned_at` starts the grace period | `app/store.py:74-77,616-632` |
| transfer | atomic move of an item (and optionally its photo) from one list to another, guarded by a snapshot | `app/store.py:784-919` |
| snapshot | the item state the client last saw; compared field by field; `note` only when the client sent it | `app/store.py:233-239` |
| receipt | transfer record keyed by `operation_id`, kept one hour; enables idempotent retry and undo | `app/store.py:87-148,784-919` |
| undo | returns a transferred item to its original position and state within one hour, only if nothing changed since | `app/store.py:921-978` |
| transfer TTL | one hour: undo deadline and receipt lifetime | `app/store.py:181` |
| bundle | several lists behind one token: 2-20 codes, sealed payload, expiry after `bundle_days` | `app/main.py:384-441`, `app/bundles.py:22-53` |
| bundle token | generated 26-character code, ungrouped; DB holds only its hash and the sealed payload | `app/bundles.py:22-43`, `app/store.py:462-470` |
| rate-limit bucket | tokens refilled continuously up to the limit, keyed by bucket name and key; `hit` consumes, `peek` does not | `app/ratelimit.py:21-52` |
| `Retry-After` | 429 responses carry the wait in whole seconds, at least 1 | `app/main.py:207-212` |
| `not_found` bucket | consumed on every miss (unknown code, unknown bundle token); shared across all routes | `app/main.py:265-291,391-399,434-441` |
| `writes` bucket | consumed per list id on every write route | `app/main.py:293-300` |
| client address key | IPv4 as-is, IPv4-mapped IPv6 as the v4, IPv6 reduced to its `/64`, non-IP unchanged; never logged | `app/ratelimit.py:64-79`, `app/main.py:223-226` |
| cleanup | deletes expired receipts and bundles, inactive lists (empty/idle day rules), orphaned photos after the grace; files removed after the commit; logs counts only | `app/cleanup.py:22-57`, `app/store.py:1120-1166` |
| empty-days rule | lists with no items and `last_access_at` older than `cleanup_empty_days` days are deleted; 0 disables | `app/store.py:1120-1148` |
| idle-days rule | non-empty lists older than `cleanup_idle_days` days are deleted; 0 disables | `app/store.py:1120-1148` |
| photo grace | orphaned photos survive `photo_grace_minutes` before deletion (undo protection adds the transfer hour) | `app/store.py:616-632,1150-1166` |
| schema migration | ordered SQL scripts with a stored version; a backup is written before migrating from a non-zero version | `app/store.py:87-148,362-424` |
| backup | `VACUUM INTO` a timestamped copy before migration; an existing file stops startup | `app/store.py:362-378` |
| privacy notice | Markdown with placeholders (operator, contact, days, sizes, URL), rendered per language; hash published in `GET /info` | `app/privacy.py:25-95` |
| placeholder | `OPERATOR`, `CONTACT`, `EMPTY_DAYS`, `IDLE_DAYS`, `MAX_PHOTO_MB`, `API_URL`, `MAX_PERSISTENT_PHOTOS`, `PHOTO_GRACE_MINUTES`, `BUNDLE_DAYS`; unknown ones stop startup | `app/privacy.py:25-51` |
| language negotiation | `lang` query, else `Accept-Language` with `q` weights (`q=0` = not acceptable), fallback `en` | `app/landing.py:7-24` |
| web shell | the built web client served from the web directory; 308 prefix redirect; `503` HTML page when unbuilt | `app/webclient.py:23-61` |
| CSP | strict Content-Security-Policy on every web response (`default-src 'none'`, scripts/styles/images only `'self'` etc.) | `app/webclient.py:10-20` |
| immutable asset | hashed asset file names (ending `-<8 hex>.`) get `Cache-Control: public, max-age=31536000, immutable` | `app/webclient.py:47-61` |
| `no-store` | forced on API-looking responses (list header or `lists`/`list`/`items`/`photos`/`images`/`events` segment) and on images | `app/webclient.py:63-70`, `app/main.py:623-645` |
| detail key | domain failures are `{"detail": "<key>"}`; the keys are normative across ports | `app/main.py:771-806` |
| 422 validation | missing/extra/wrong-typed fields; conditions normative, body shape framework-defined | `app/main.py:83-150,387-389` |
| `schema_outdated` | PHP target only: `503` while a deployment's migrations are pending | portability decision in `01-spec.md` |
| Pest | PHP test framework; the pytest names in `01-spec.md` are the acceptance map | portability decision in `01-spec.md` |
