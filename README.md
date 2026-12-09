# Wocheneinkauf API

[![CI](https://github.com/cabi/wocheneinkauf-api/actions/workflows/ci.yml/badge.svg)](https://github.com/cabi/wocheneinkauf-api/actions/workflows/ci.yml)

Sync server for the Wocheneinkauf shopping-list app: a PHP 8.4 / Symfony 8.2
port of the original Python implementation at
[gitlab.com/wocheneinkauf/api](https://gitlab.com/wocheneinkauf/api),
meant to serve the same mobile clients and the same operations setup.

Everything runs in [ddev](https://ddev.com). There is no need for PHP, Composer
or Node on the host.

## Requirements

- Docker (or a compatible container runtime)
- ddev >= 1.25

## Quick start

```bash
ddev start
ddev composer install
ddev exec npm ci --prefix web
ddev composer test          # creates the test database, then runs Pest
make test                    # same, via the Makefile
make qa                      # tests + PHPStan + PHPMD
make release                 # production release for the upload, needs deploy/.env.production.local
make release-stage           # the built release on Apache and php-fpm (make release-unstage stops it)
```

The site is served at <http://wocheneinkauf-api.ddev.site> (docroot `public/`).
The API and the web shell are mounted under `WOCHENEINKAUF_API_PREFIX` (default
`/`): the shell answers at `{prefix}/` and the API routes under the same prefix.

`make help` lists the host-side wrappers for the ddev commands (`start`,
`stop`, `logs`, `ssh`, `test`, `phpstan`, `phpmd`, `qa`, `build`, `release`,
`release-stage`, `release-unstage`, ...).

## Quality gates

| Command                 | Tool                                                    |
| ----------------------- | ------------------------------------------------------- |
| `ddev composer test`     | Pest 4 (PHPUnit 12 underneath)                          |
| `ddev composer phpstan`  | PHPStan level 10 + strict/deprecation/symfony/doctrine  |
| `ddev composer phpmd`    | PHPMD with `phpmd.xml`                                  |
| `ddev composer qa`       | all of the above                                        |
| `make test-e2e`         | workflow tests against a running server, `tests/E2E`    |

`composer phpstan` warms the Symfony container first, because
`phpstan/phpstan-symfony` reads `var/cache/dev/App_KernelDevDebugContainer.xml`.
A baseline file is deliberately not used.

## Configuration

Configuration comes from environment variables, all named like in the Python
deployment so existing operations configuration transfers unchanged. `.env`
(committed) holds the defaults and documents every variable; `.env.test`
overrides what the test suite needs (separate database
`wocheneinkauf_test`, a privacy-notice operator). Put local overrides into
`.env.local`, which is git-ignored.

`composer test` and `make test` create the `wocheneinkauf_test` database
(`test:prepare`) before running Pest, so no manual step is needed. `.ddev`
also creates and grants the database on every `ddev start`.

Two settings keep PHP workers free on small hosting packages:
`WOCHENEINKAUF_EVENTS_PER_LIST` (default 4) and `WOCHENEINKAUF_EVENTS_TOTAL`
(default 0, off) limit how many long polls (`GET /events`) may be open at the
same time. A poll above a limit gets `429` with a `Retry-After` header. When
`DEFAULT_URI` is an `https://` address, the server redirects every plain HTTP
request to HTTPS; `make release` adds that redirect to the `public/.htaccess`
of the release.

## Writing tests

Pest is the test framework; every test folder (`tests/Api`, `tests/Unit`,
`tests/Store`, `tests/Setup`) binds to `App\Tests\ApiTestCase`, which extends Symfony's
`WebTestCase`. Before each test the base case:

- applies `tests/Support/schema.sql` (idempotent) and resets every table:
  rows are deleted in foreign-key order and the auto-increment counters restart
  at 1, so ids are deterministic like the Python fresh-database fixtures;
- points `WOCHENEINKAUF_IMAGES` at a fresh temp directory and wipes it
  afterwards;
- restores `$_ENV` and `$_SERVER` after the test.

The helpers are static methods on `ApiTestCase` (PHPStan cannot see Pest's
binding, and helper names must not start with `test`):

- `request(method, uri, [json, raw, query, headers])` returns an `ApiResponse`
  value object with `status`, `headers`, `json` and `raw`;
- `h(code)`, `bundle(token)`, `target(code)` build the list/bundle/target
  request headers;
- `createList(name)`, `addItem(text, code, fields)`,
  `uploadPhoto(bytes, code, query)`, `events(code, since)` are the common
  request shortcuts; `assertStatusCode` and `assertDetail` check the response;
- `JPEG` and `CODE_RE` are the raw image body and list-code shape constants;
- `withEnv([...])` overrides an environment variable before the first request
  of a test (the kernel boots once per client, so call it before any request);
- `mockTime(...)` freezes the clock (Symfony Clock), `secondConnection()` opens
  a second DBAL connection for concurrency tests, and `serviceContainer()` /
  `bootTestKernel()` expose the kernel services.

`tests/E2E` is different: black-box workflow tests against a running server,
bound to `E2ETestCase` (plain PHPUnit, `symfony/http-client`, no kernel). They
run only with `--group e2e` and are skipped unless `WOCHENEINKAUF_E2E_URL` is
set (base URL including the API prefix). `make test-e2e` points them at the
staging project of `make release-stage`; `WOCHENEINKAUF_E2E_TOKEN` lets the
first test run `POST /setup/migrate` when `/healthz` reports `schema_outdated`.
The same suite passes against the Python original, which shows that the tests
describe the original's behaviour.

## Web client

`web/` holds the Vite/TypeScript client copied from the Python deployment
(`web/e2e` and `web/test-server.mjs` included). Build it with
`ddev exec npm run build --prefix web`; Vite writes the build to `app/web/`.

## Setup

Doctrine migrations in `src/Migrations/` create the schema. While a migration
is pending, the API answers every request with `503 {"detail": "schema_outdated"}`;
only the web shell and the setup endpoint stay available.

- Development: `ddev exec bin/console doctrine:migrations:migrate -n`.
- Production: set `WOCHENEINKAUF_SETUP_TOKEN` (at least 32 characters, the
  release build refuses a shorter one) and call
  `POST {prefix}/setup/migrate` with the JSON body `{"token": "<token>"}`. It
  answers `200 {"ok": true, "migrations": <n>}`, `401 {"detail": "unauthorized"}`
  for a wrong token and `500 {"detail": "migration failed"}` when a migration
  fails. Wrong tokens count in the `not_found` rate limit (30 per minute and
  client, then `429`). Without a token the endpoint does not exist (404).

## Documentation

Design, OpenAPI draft, C4 model and glossary live in [`docs/`](docs/README.md).

The port is verified against the test suite of the Python implementation:
[`docs/07-test-map.md`](docs/07-test-map.md) maps every pytest function to the
Pest case that ports it, and `make coverage` checks that no function of the
Python suite is missing from the map. The behaviour that differs on purpose is
listed in [`docs/01-spec.md`](docs/01-spec.md) under "Differences unavoidable
in the target".

## Upstream

This project is a port of the Python implementation at
[gitlab.com/wocheneinkauf/api](https://gitlab.com/wocheneinkauf/api). The
upstream version it is based on is pinned in `upstream.json`;
`CHANGELOG.md` lists what was taken over from each upstream version and what
this project changed itself. The procedure and the prompt for an update to a
newer upstream version are in
[`docs/09-upstream-sync.md`](docs/09-upstream-sync.md).

## Deployment

The server is deployed without SSH: `make release` assembles `var/release`
with a production `vendor/` directory and the configuration from
`deploy/.env.production.local` compiled into `.env.local.php`. The directory is
uploaded over SFTP or FTPS into a fresh directory of a shared hosting account
(Apache or compatible with `.htaccess`, PHP 8.4, one MariaDB database), and
the document root is pointed at its `public/` directory. The database migrations run
through `POST {prefix}/setup/migrate`, protected by `WOCHENEINKAUF_SETUP_TOKEN`.

Requirements for the hoster, the upload order, the first setup, updates,
rollback and logs are described in [`docs/08-deployment.md`](docs/08-deployment.md).
The web client can be put behind a password while the API stays open for the
apps: see "Password for the web client" in [`docs/08-deployment.md`](docs/08-deployment.md).

GitHub Actions deploys as well. Every push runs the tests and builds a release
with dummy values. A pushed tag such as `v1.2.0` builds the release with the
secrets of the production environment, uploads it over FTP and runs the
migration. A manual run of the workflow Deploy with the target `null` is a dry
run of both steps. See "Deployment with GitHub Actions" in
[`docs/08-deployment.md`](docs/08-deployment.md).

## License

This project is a **modified version of Wocheneinkauf**: an independent PHP
port of its sync server and a copy of its web client. The original project is
[Wocheneinkauf](https://wocheneinkauf.app) by
[jkuettner](https://gitlab.com/jkuettner), published at
[gitlab.com/wocheneinkauf/api](https://gitlab.com/wocheneinkauf/api) and,
as its README says, co-authored by Claude, an AI coding assistant by
Anthropic. This port is based on its version `v0.0.5`
([`upstream.json`](upstream.json)); what was taken over and what was changed,
with dates, is in [`CHANGELOG.md`](CHANGELOG.md).

Like the original, this project is licensed under the **GNU Affero General
Public License, version 3 or later** (AGPL-3.0-or-later). The licence text is
in [LICENSE](LICENSE), unchanged, with the notices of both projects at its
top. In short:

- Copies and modified versions stay under this licence, and modifications
  carry a notice and their dates.
- The network clause applies to a running installation: everybody who uses
  the server or the web client over a network is offered the **source code of
  this version** at <https://github.com/cabi/wocheneinkauf-api>, where the
  "Source code" link of the web client leads.
