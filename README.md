# Wocheneinkauf API

Sync server for the Wocheneinkauf shopping-list app: a PHP 8.4 / Symfony 8 /
API Platform 5 port of the Python implementation, meant to serve the same
mobile clients and the same operations setup.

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
ddev composer test:prepare   # creates the wocheneinkauf_test database
make test                    # or: ddev composer test
make qa                      # tests + PHPStan + PHPMD
```

The site is served at <http://wocheneinkauf-api.ddev.site> (docroot `public/`),
the API is mounted under `/api` once resources exist.

`make help` lists the host-side wrappers for the ddev commands (`start`,
`stop`, `logs`, `ssh`, `test`, `phpstan`, `phpmd`, `qa`, `build`, ...).

## Quality gates

| Command                 | Tool                                                    |
| ----------------------- | ------------------------------------------------------- |
| `ddev composer test`     | Pest 4 (PHPUnit 12 underneath)                          |
| `ddev composer phpstan`  | PHPStan level 10 + strict/deprecation/symfony/doctrine  |
| `ddev composer phpmd`    | PHPMD with `phpmd.xml`                                  |
| `ddev composer qa`       | all of the above                                        |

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

The test database has to exist before the first `composer test` run:

```bash
ddev composer test:prepare
```

## Web client

`web/` holds the Vite/TypeScript client copied from the Python deployment
(`web/e2e` and `web/test-server.mjs` included). Build it with
`ddev exec npm run build --prefix web`; Vite writes the build to `app/web/`.

## Documentation

Design, OpenAPI draft, C4 model and glossary live in [`docs/`](docs/README.md).

## Deployment

To be written.
