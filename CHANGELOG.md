# Changelog

All notable changes to this project are documented here. The project is a
PHP port of the Python API at
[gitlab.com/wocheneinkauf/api](https://gitlab.com/wocheneinkauf/api) (the
"upstream"). The upstream version it is based on is pinned in
[`upstream.json`](upstream.json) and repeated under every release.

Every release has two kinds of entries:

- **Synced from upstream**: changes taken over from a newer upstream version,
  each with the upstream tag, commit or merge request it comes from.
- **Own changes**: everything this project adds or does differently. These do
  not exist upstream and have to be kept when syncing; the procedure is in
  [`docs/09-upstream-sync.md`](docs/09-upstream-sync.md).

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
The versions are this project's release tags (`vMAJOR.MINOR.PATCH`).

## [Unreleased]

### Synced from upstream

Nothing pending. Upstream `v0.0.5` is the newest release tag, and `main`
points at the same commit (checked on 2026-12-09 with `git fetch --tags`).

### Own changes

- `77febf1` docs(deploy): the first archive deployment needs the line for the
  one-time script in the rules of the web password that are already on the
  server; the deployment stops with `401` before anything changes otherwise.

## [1.0.5] — 2026-12-10

Based on upstream `v0.0.5` (`a7bc028`). No sync.

### Own changes

- The first deployment of 1.0.4 stopped before the switch: the one-time
  script of the deployment sat behind the password of the web client, so the
  workflow of GitHub Actions, which sends none, got no answer. The password
  rules of the build leave `unpack-` with 32 hex digits open now (8084ac9).
- `make test-e2e WEB_PASSWORD=1` has run its tests without the password since
  the release 1.0.4 was built: a masked value had replaced the `1` of the
  variable in the `Makefile`. The variable now takes the value of the
  argument, so the stage with the password is covered again (8084ac9).

## [1.0.4] — 2026-12-10

Based on upstream `v0.0.5` (`a7bc028`). No sync.

### Own changes

- Rate limit rows in the `rate_buckets` table live for the whole window of
  their bucket (a minute, an hour, a day) instead of until the bucket is full
  again. Nothing changes for clients. The test `writes` of
  `tests/Api/RateLimitTest.php` failed once in CI on a slow runner, because its
  row expired while the clock of the test stood still (3a03204).
- The deployment with GitHub Actions uploads the release as one archive,
  together with a script that switches it in on the server
  (`tools/unpack.php`), instead of some 3,000 single files: that upload took
  99 minutes, the archive is about 5 MB. The previous release stays in
  `.release-old` for a rollback, which a manual run of the workflow Deploy
  with the new target `rollback` does. The deployment needs the new secret
  `WOCHENEINKAUF_DEPLOY_TOKEN`. The build refuses `WOCHENEINKAUF_IMAGES`
  inside `app/`, `bin/`, `config/`, `src/` or `vendor/` now, like inside
  `public/`, because a deployment replaces these directories (030334c,
  af811b9).

## [1.0.3] — 2026-12-09

Based on upstream `v0.0.5` (`a7bc028`). No sync.

### Own changes

- Pin of the upstream version (`upstream.json`), this changelog and the
  sync procedure with its prompt (`docs/09-upstream-sync.md`) (2d8ffcd).
- `tools/build-release.php` warns when the web client in `app/web/` is older
  than its sources, because the release would ship that outdated client
  (b7f15dd).
- Attribution of the original project in `README.md` (section "License") and
  in `LICENSE` (notice of the modified version above the original notice)
  (0f170a8).
- The "Source code" link of the web client points at this repository, as the
  AGPL requires for a modified version offered over a network (2371991).
- `README.md` has a hosting part (requirements, deploy, configuration, setup
  and updates) before the development part (ddev, quick start, tests). The
  documentation index and the specification name the upstream repository
  instead of local paths (48fe72f).
- `AGENTS.md` is rewritten for this project and replaces the text of the
  Symfony skeleton: the rules of the port (the Pest cases as the contract, the
  listener chain, exceptions, DBAL), ddev and Pest instead of commands this
  project does not have, Conventional Commits, and the rule and the template
  for the entries of this changelog (5b3df7e, c2729cf).

## [1.0.2] — 2026-12-09

Based on upstream `v0.0.5` (`a7bc028`). No sync.

### Own changes

**Deployment**

- Optional password for the web client while the API stays open for the apps:
  `WOCHENEINKAUF_HTPASSWD` (content) and `WOCHENEINKAUF_HTPASSWD_FILE` (path
  outside `public/`) add an HTTP Basic block to the release's
  `public/.htaccess`; the password file is uploaded right before `public/`,
  because that `.htaccess` refers to it (105d8d2, 84a82ec). Without the two
  settings nothing changes.
- Deploy workflow: the values are defined once for every step, so the step
  that clears the setup token after the migration has them too (df5bdcb).
- Release build: the web client build moved into its own class (e2eae59).

## [1.0.1] — 2026-12-09

Based on upstream `v0.0.5` (`a7bc028`). No sync.

### Own changes

- Fix: `DATABASE_URL` is read with `%env(DATABASE_URL)%`. With the `resolve:`
  prefix Symfony read the percent signs of an encoded password as container
  parameters, and every request of release 1.0.0 failed (24440e6).
- Deploy: every transferred file is logged; the upload gets more time
  (4988a27).

## [1.0.0] — 2026-12-09

First release. Based on upstream `v0.0.5` (`a7bc028`, "Add a theme choice to
the browser settings", merge request !8).

### Ported from upstream v0.0.5

**API**

- Every endpoint of the Python API as Symfony controllers for PHP 8.4 on
  MariaDB 10.11: lists, items, notes, offline changes, photos and images,
  transfers with undo, bundles, events, words, info, privacy and the web
  shell. The wire format is the same (statuses, `{"detail": …}` errors,
  headers, JSON bytes, codes, rate limits, cleanup rules); it is specified
  with citations into the Python source in
  [`docs/01-spec.md`](docs/01-spec.md) and [`docs/02-openapi.yaml`](docs/02-openapi.yaml).

**Tests**

- 206 of the 210 pytest functions are ported to Pest, 4 do not apply to the
  PHP target (SQLite backup and schema-version checks); the CLI `wek` is not
  ported. [`docs/07-test-map.md`](docs/07-test-map.md) maps every function, and
  `make coverage` checks the map against the upstream test suite.

**Web client**

- A copy of the upstream `web/` directory (Vite, PWA), built into every
  release and served by the web shell with the same security headers.

**Documentation**

- Specification, OpenAPI 3.1, C4 model, state diagrams, glossary and the
  deployment guide in [`docs/`](docs/README.md).

### Own changes

**Runtime and deployment** (the server has FTP only, no SSH, console or cron)

- `POST {prefix}/setup/migrate` runs the database migration; until then every
  request of the API and the web shell answers `503 {"detail":"schema_outdated"}`.
- Release build (`make release`): production `vendor/`, `.env.local.php`,
  redirect to HTTPS and HSTS when the site URL is `https`, deny-all files for
  the release root and `var/`, `/healthz` refuses a document root that is not
  `public/`.
- GitHub Actions: CI, release build and deployment over FTPS on a pushed tag;
  `tools/deploy-ftp.sh` uploads the release entry by entry.

**Behaviour that differs from the Python server** (accepted and documented in
`docs/01-spec.md`, "Differences unavoidable in the target")

- Long polling reads the list revision from the database about once a second
  instead of an in-process notifier. Waiting `/events` requests are capped
  (`WOCHENEINKAUF_EVENTS_PER_LIST` 4, `WOCHENEINKAUF_EVENTS_TOTAL` 0 = off)
  with `429` and `Retry-After`, so open tabs cannot starve the php-fpm pool.
- The cleanup runs after a response (`kernel.terminate`), at most one pass per
  `WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES` for the whole installation (the
  schedule is kept in the database) and not while the schema is outdated —
  instead of a loop task.
- Rate-limit buckets live in the database (`rate_buckets`) and are serialized
  across the php-fpm workers; wrong setup tokens count against the `not_found`
  bucket.
- Validation errors carry one string `"<location>: <message>"` with pydantic's
  wording instead of a list of errors; integers beyond 64 bits answer `422`;
  JSON that Python cannot store (NaN, Infinity, invalid UTF-8) answers `422`
  instead of `500`.
- Unhandled errors answer `500 {"detail":"Internal Server Error"}` as JSON.
- The header `X-HTTP-Method-Override` is ignored, as it is under uvicorn.

**Security hardening beyond upstream**

- `X-Content-Type-Options: nosniff` on image responses; invalid UTF-8 in query
  strings answers `422`; a log hint when visitors arrive through an untrusted
  proxy; a setup token must have at least 32 characters in the release build.

**Web client**

- The PWA icons are served from `/app-icons/` instead of `/icons/`: the
  Apache of Debian and Ubuntu ships a global `Alias /icons/` that a
  `.htaccess` cannot undo (8734234). These are the only two changes to the
  copy: `web/index.html` and `web/build-worker.mjs`.
- `GET /docs.json` (the OpenAPI document) exists in the dev environment only.

**Quality assurance** (not part of upstream)

- ddev with PHP 8.4, MariaDB 10.11 and Apache; a Pest harness with schema
  reset, environment and time control; PHPStan level 10 with the strict,
  deprecation, Symfony and Doctrine rules; PHPMD; Redocly lint and Mermaid
  validation of the documentation.
- Black-box workflow tests against a running Apache + php-fpm stage
  (`make test-e2e`).

[Unreleased]: https://github.com/cabi/wocheneinkauf-api/compare/v1.0.5...HEAD
[1.0.5]: https://github.com/cabi/wocheneinkauf-api/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/cabi/wocheneinkauf-api/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/cabi/wocheneinkauf-api/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/cabi/wocheneinkauf-api/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/cabi/wocheneinkauf-api/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/cabi/wocheneinkauf-api/tree/v1.0.0
