# Wocheneinkauf API

[![CI](https://github.com/cabi/wocheneinkauf-api/actions/workflows/ci.yml/badge.svg)](https://github.com/cabi/wocheneinkauf-api/actions/workflows/ci.yml)

Sync server for the Wocheneinkauf shopping-list app: a PHP 8.4 / Symfony 8.2
port of the original Python implementation at
[gitlab.com/wocheneinkauf/api](https://gitlab.com/wocheneinkauf/api),
meant to serve the same mobile clients and the same operations setup.

The server runs on shared hosting without SSH. The guide for operators is
[`docs/08-deployment.md`](docs/08-deployment.md); the sections under "Hosting"
give the short form and name the sections of the guide that hold the details.

## Hosting

### Requirements

- Apache 2.4 (at least 2.4.71) with `AllowOverride All` for the release
  directory and `mod_rewrite`. The document root is the `public/` directory of
  the release.
- PHP 8.4 (at least 8.4.28) with `pdo_mysql`, `mbstring`, `xml`, `ctype`,
  `iconv` and `fileinfo`.
- MariaDB 10.x (for 10.11: at least 10.11.20) or MySQL 8, with one empty
  `utf8mb4` database. The database user creates and alters the tables.
- SFTP or FTPS for the upload, and HTTPS for the installation.
- A writable `var/` directory in the release: cache, photos and logs.

Three limits of the hosting package matter: `max_execution_time` at least
`WOCHENEINKAUF_LONG_POLL_SECONDS + 5` seconds (30 with the default of 25),
`post_max_size` at least 8M and never `0`, and enough PHP-FPM workers for the
open tabs, because every open long poll holds one. The reasons and the
measurements are in "What the hoster must provide" in
[`docs/08-deployment.md`](docs/08-deployment.md).

### Deploy

A release is a directory with the application, a production `vendor/`
directory, the built web client and the configuration compiled into
`.env.local.php`. It is uploaded to the server, and the document root points
at its `public/` directory. The database migrations run through
`POST {prefix}/setup/migrate`, protected by `WOCHENEINKAUF_SETUP_TOKEN`.

- **With GitHub Actions** (how this installation is deployed): every push
  runs the tests and builds a release with dummy values. A pushed tag such as
  `v1.2.0` builds the release with the secrets of the production environment,
  uploads it over FTPS as one archive, which a script on the server switches
  in, runs the migration and clears the setup token. A manual run of the
  workflow Deploy with the target `null` is a dry run of the steps, and the
  target `rollback` restores the previous release. See "Deployment with
  GitHub Actions" in
  [`docs/08-deployment.md`](docs/08-deployment.md).
- **By hand**: `make release` assembles `var/release` from the configuration
  `deploy/.env.production.local`, and an SFTP or FTPS client uploads it, file
  by file or as one archive.
  See "Build the release" and "Upload by hand" in the guide; it also describes
  the upload order.

### Configuration

Configuration comes from environment variables, all named like in the Python
deployment so existing operations configuration transfers unchanged.
`deploy/.env.production.local.example` lists them with their meanings. The
mandatory ones are `APP_SECRET`, `DATABASE_URL`, `DEFAULT_URI`,
`WOCHENEINKAUF_API_PREFIX`, `WOCHENEINKAUF_PRIVACY` and
`WOCHENEINKAUF_SETUP_TOKEN`, with `TRUSTED_PROXIES` set when the hoster puts a
proxy in front. With GitHub Actions the same values are the secrets and
variables of the repository ("Secrets and variables" in the guide).

Four settings matter on every installation:

- `WOCHENEINKAUF_EVENTS_PER_LIST` (default 4) and `WOCHENEINKAUF_EVENTS_TOTAL`
  (default 0, off) limit how many long polls (`GET /events`) may be open at
  the same time. Every open poll holds a PHP worker; a poll above a limit gets
  `429` with a `Retry-After` header. Keep `WOCHENEINKAUF_EVENTS_TOTAL` at
  `pm.max_children - 4` or below.
- When `DEFAULT_URI` is an `https://` address, the server redirects every
  plain HTTP request to HTTPS; the release build adds that redirect to the
  `public/.htaccess` of the release.
- `WOCHENEINKAUF_HTPASSWD_FILE` puts the web client behind a password while
  the API stays open for the apps. See "Password for the web client" in
  [`docs/08-deployment.md`](docs/08-deployment.md).
- `WOCHENEINKAUF_IMAGES` must lie outside the document root. Point it to a
  directory outside the release directories when every release gets its own
  directory, so the photos are still found after a switch.

### Setup and updates

While a migration is pending, the API answers every request with
`503 {"detail": "schema_outdated"}`; only the web shell and the setup
endpoint stay available. Call `POST {prefix}/setup/migrate` with the JSON body
`{"token": "<token>"}`. It answers `200 {"ok": true, "migrations": <n>}`,
`401 {"detail": "unauthorized"}` for a wrong token and
`500 {"detail": "migration failed"}` when a migration fails. Wrong tokens count
in the `not_found` rate limit (30 per minute and client, then `429`). Without
a token the endpoint does not exist (404), so the token is cleared right after
the setup.

With GitHub Actions an update is one pushed tag. By hand, an update is a new
release in a new directory with the document root switched to it, and a
rollback is the switch back. Both ways and the logs are described in "First
setup", "Updates", "Rollback" and "Logs" in
[`docs/08-deployment.md`](docs/08-deployment.md). Nothing on the server needs
the console, a shell or cron.

## Development

### Requirements

- Docker (or a compatible container runtime)
- ddev >= 1.25

Everything runs in [ddev](https://ddev.com). There is no need for PHP, Composer
or Node on the host.

### Quick start

```bash
ddev start
ddev composer install
ddev exec npm ci --prefix web
ddev exec bin/console doctrine:migrations:migrate -n   # schema of the dev database
ddev composer test                                     # test database, then Pest
make qa                                                # tests + PHPStan + PHPMD
```

The site is served at <http://wocheneinkauf-api.ddev.site> (docroot `public/`).
The API and the web shell are mounted under `WOCHENEINKAUF_API_PREFIX` (default
`/`): the shell answers at `{prefix}/` and the API routes under the same prefix.

`make help` lists the host-side wrappers for the ddev commands (`start`,
`stop`, `logs`, `ssh`, `test`, `phpstan`, `phpmd`, `qa`, `build`, `release`,
`release-stage`, `release-unstage`, ...).

### Quality gates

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

### Configuration

`.env` (committed) holds the defaults and documents every variable; `.env.test`
overrides what the test suite needs (separate database
`wocheneinkauf_test`, a privacy-notice operator). Put local overrides into
`.env.local`, which is git-ignored.

`composer test` and `make test` create the `wocheneinkauf_test` database
(`test:prepare`) before running Pest, so no manual step is needed. `.ddev`
also creates and grants the database on every `ddev start`.

### Database schema

Doctrine migrations in `src/Migrations/` create the schema. Run them in the
development project with `ddev exec bin/console doctrine:migrations:migrate -n`.
On the server they run through the setup endpoint (see "Setup and updates"
above).

### Writing tests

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

### Web client

`web/` holds the Vite/TypeScript client copied from the Python deployment
(`web/e2e` and `web/test-server.mjs` included). Build it with
`ddev exec npm run build --prefix web`; Vite writes the build to `app/web/`.

### Checking a release locally

`make release` assembles `var/release`, the production release for the upload.
It needs the configuration in `deploy/.env.production.local` (copy it from
`deploy/.env.production.local.example`).

`make release-stage` runs the built release the way the hoster does, with
Apache 2.4 and php-fpm, in a second ddev project; `make test-e2e` runs the
workflow tests against it, and `make release-unstage` stops and removes it.
See "Check the release locally" in
[`docs/08-deployment.md`](docs/08-deployment.md).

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
