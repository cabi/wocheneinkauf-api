# Open questions

Decisions to make while porting to PHP. Each item states the Python
behaviour and what the port must decide. The wire format follows the Python
implementation exactly; only the implementation behind it is open.

1. `POST /photos` returns `200`, not `201`, because the route sets no explicit
   status code (`app/main.py:529-570`). Keep `200` in the PHP port so clients
   written against the Python API keep working.
2. The unbuilt web shell answers `503` with an HTML page whose text is
   `<h1>Wocheneinkauf</h1><p>Webclient nicht gebaut / Web client not built...`
   (`app/webclient.py:25-41`). Port the text verbatim, including the German
   half of the sentence.
3. `GET /words` entries are `{"word", "emoji"}` objects, and `words_hash` is
   the first 16 hex characters of the SHA-256 of that JSON with Python's
   default separators (`app/emojis.py:417-432`). Lock a generated fixture of
   the word list into the PHP port and recompute the hash from the fixture so
   the two implementations publish the same hash.
4. Long polls wake in-process via the notifier (`app/notifier.py:12-61`),
   which works because the reference server is one process. PHP-FPM is
   request-scoped, so the port polls the list revision in the database about
   once per second while a request waits. Wake-up latency may grow to the
   polling interval; the observable revision sequence is unchanged.
5. Rate-limit buckets live in memory and reset on restart
   (`app/ratelimit.py:12-61`). The port uses Symfony RateLimiter with DB
   storage keyed by a salted hash of the client IP, so limits survive
   restarts. Capacity, refill and the peek/consume order stay as specified.
6. Cleanup runs in a loop in the Python process (`app/cleanup.py:44-57`). The
   port runs the same steps after responses through `kernel.terminate`, so the
   database is always cleaned shortly after activity, never mid-request.
7. Unicode length: Python `len` counts code points. The port must use
   Unicode-aware length (`mb_strlen`) and casefolding for the duplicate key,
   and must test emoji, combining marks, umlauts and non-ASCII casefold
   equivalence against the Python behaviour (`app/store.py:262-268`).
8. Client addresses: the reference server relies on
   `uvicorn --proxy-headers` with `FORWARDED_ALLOW_IPS`; `client_ip` is the
   documented trust boundary (`app/main.py:223-226`). The port configures
   Apache as the trusted proxy, hashes the address the same way
   (IPv4 as-is, IPv6 to `/64`, `app/ratelimit.py:64-79`) and never stores raw
   addresses.
9. Deployments migrate the database on demand. While migrations are pending
   the port answers `503 {"detail": "schema_outdated"}`; a token-protected
   migration endpoint applies the schema scripts, mirroring
   `app/store.py:362-424`. See `03-c4.md` "Deploy and migrate".
10. Transfer conflict details (`transfer_changed`, `transfer_duplicate`,
    `transfer_expired`, `transfer_not_found`, `transfer_target_not_found`,
    `transfer_same_list`) are part of the wire format and must be preserved
    exactly, including the status codes (`app/store.py:784-978`).
11. `docs/redocly.yaml` disables only style rules; the OpenAPI document must
    remain valid OpenAPI 3.1 for `npx -y @redocly/cli lint`.
12. This task only touches `docs/`; no source changes in either repository.
