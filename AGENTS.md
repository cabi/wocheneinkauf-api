# AGENTS.md

This is the PHP 8.4 / Symfony port of the Wocheneinkauf API, a Python project
(https://gitlab.com/wocheneinkauf/api). `README.md` has the commands for
development, quality gates, tests, web client and release; `docs/README.md`
lists the documents. This file says what they don't.

## The port

- The Python implementation is the reference for every behaviour.
  `docs/01-spec.md` is the normative specification and `docs/02-openapi.yaml`
  its machine-readable form. A difference the port has on purpose is written
  in `docs/01-spec.md` under "Differences unavoidable in the target"; add a
  new one there.
- The Pest cases in `tests/Api`, `tests/Unit`, `tests/Store` and `tests/Setup`
  are the port of the Python test suite, and they are the contract: a red test
  means the code is wrong. Change a test only when the Python source proves
  the test wrong; keep its name `it('<pytest name> — …')` and the docblock
  that cites the Python file and line.
- `make coverage` maps every pytest function to its Pest case and writes
  `docs/07-test-map.md`. The file is generated: never edit it, run the
  command.
- `docs/09-upstream-sync.md` maps every upstream file to the files of this
  project. Use it to find where something lives before you search.
- Every API request passes an ordered chain of listeners in `src/Http/`
  (`#[AsEventListener]` with a priority: JSON syntax, list authentication,
  body validation). A cross-cutting concern is a listener there, not code in
  a controller.
- Controllers and services throw an `App\Exception\ApiException` subclass;
  `src/Http/ApiErrorListener.php` turns it into `{"detail": …}`. Throw, and
  never build an error response by hand.
- Data access is Doctrine DBAL only, in `src/Store/Store.php`; there is no
  ORM. The schema lives twice and both copies must match: the migrations in
  `src/Migrations/` and `tests/Support/schema.sql`, which the test harness
  applies.

## Workflow

- `make help` lists every command. `make qa` (Pest, PHPStan level 10, PHPMD)
  passes before you commit; there is no PHPStan baseline.
- Run PHPMD through `make phpmd`. A direct `vendor/bin/phpmd` reuses a stale
  pdepend cache and hides violations.
- Environment variables for a command in ddev go into one quoted argument:
  `ddev exec "VAR='value' vendor/bin/pest"`.
- Push `main` when the task says so. A pushed tag `vX.Y.Z` deploys to the
  live server ("Cut a release" in `docs/08-deployment.md`): create one only
  when the user asks for a release.
- Production values live in GitHub Actions and in `deploy/.env.production.local`
  (ignored by git). Keep them out of the repository, tests, logs and chat;
  `deploy/.env.production.local.example` is the template.

## Web client

`web/` is the upstream web client (TypeScript, Vite) with local changes. The
changed files are listed in `docs/09-upstream-sync.md`: when you change a file
under `web/`, add it to that list and to `CHANGELOG.md`. UI strings come in
German and English in `web/src/i18n.ts`.

## Symfony

- `composer.json` and `symfony.lock` say what is installed.
- Before you write infrastructure code or add a third-party library, check
  whether a Symfony component does the job (Lock, Cache, HttpClient,
  RateLimiter, ...); `composer require` installs it.
- Since Symfony 8.2, each component is configured at its own root key
  (`cache:`, `validation:`, ...), not under `framework:`.
- `config/reference.php` describes every option of the installed bundles;
  `config/schema.json` is their schema. Read them instead of guessing. Don't
  set an option to its default value.
- Prefer attributes (`#[Route]`, `#[AsEventListener]`, `#[Autowire]`) over
  YAML; services are autowired and autoconfigured.
- `.env` holds default values only; secrets go to `.env.local` (ignored).
- Commands run in the container: `ddev exec bin/console ...`. In dev there is
  no need to clear the cache. When a request fails, read `var/log/dev.log`
  (`make logs`).
- What you remember about Symfony may be outdated. Look it up:
  `debug:autowiring <keyword>`, `debug:config <root key>`, `debug:router`,
  `lint:container`, `lint:yaml config/`; `vendor/symfony/<package>/CHANGELOG.md`
  for what a version added or deprecated; https://symfony.com/doc/current/.

## Writing

These rules apply to comments, commit messages, docs and anything written for
the team:

- Write plain, factual English, because many readers aren't native speakers.
  Write one idea per sentence and use verbs in their everyday sense. Repeat
  the noun instead of using a pronoun that makes the reader look back.
- State facts, not how good they are. Avoid words like "robust", "seamless",
  "powerful" or "simply", exclamation marks and emoji.
- Start with what changes for the reader, then explain why. Don't repeat what
  the code or the diff already shows.
- Use commas, colons and parentheses, not em-dashes.
- A commit subject follows Conventional Commits (`feat(lists): ...`,
  `fix(deploy): ...`, `docs: ...`); add a body when the reason isn't obvious.

### Changelog

Every commit that changes what a user, an operator or the next developer gets
adds a line under *Unreleased* in `CHANGELOG.md`, in the same commit: behaviour
of the API or the web client, configuration, release build, deployment,
documentation, a dependency. Refactorings, new tests and comment changes need
no line.

A line says what changed for the reader, why when the diff does not show it,
and ends with the commit's short hash in parentheses. The hash exists only
after the commit: add it with the next changelog commit or at the release.
Lines of one kind form a bold group below `### Own changes`.

```markdown
## [Unreleased]

### Synced from upstream

Nothing pending. Upstream `v0.0.5` is the newest release tag, ... (or the
changes taken over, each with the upstream tag, commit or merge request)

### Own changes

- What changed, for whom and why (`abc1234`).
```

A release turns *Unreleased* into `## [MAJOR.MINOR.PATCH] — YYYY-MM-DD` with
the line ``Based on upstream `<tag>` (`<short hash>`). No sync.`` (or the
upstream version synced to) below it, and starts a new empty *Unreleased*.
Patch for fixes and documentation, minor for new behaviour or a setting,
major for incompatible changes.

## Code

- Write a comment only for what the code can't say: a reason, a reference to
  the spec, a non-obvious constraint. Don't narrate the code.
- Fix a bug by writing a test that reproduces it first.
- Keep the diff to what the task needs: no unrelated renames, reformatting or
  refactoring.

## When a package gets in the way

These rules apply to bugs, missing features and slow code paths in Symfony or
any other package:

- Check that the problem is real before you write a workaround: reproduce it
  in a few lines, compare the installed version with the latest release,
  search the issues and pull requests of the project.
- For a performance issue, measure first and keep the numbers.
- Keep the workaround small and link the upstream issue or pull request in a
  comment, so that it can be removed after the fix.
- Offer to report it upstream: draft the issue with the reproduction or the
  numbers, or a pull request with a test. Ask before posting anything, since
  it is published under the name of the person you work for. Report security
  issues privately, as the project's security policy says.
