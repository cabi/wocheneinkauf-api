# Deployment over FTP

The server runs on shared hosting without SSH: an Apache with `.htaccess`,
PHP-FPM 8.4 and one MariaDB database. The document root is the uploaded
`public/` directory. Nothing on the server needs the console, a shell or cron.

A release is a directory with the application, a production `vendor/`
directory, the built web client and the configuration compiled into
`.env.local.php`. Two ways bring it to the server:

- by hand: `make release` builds the directory on your machine, you upload it
  with an SFTP or FTPS client (section 5) and run the database migrations
  through an HTTP endpoint (section 6);
- with GitHub Actions: a pushed tag builds the release, uploads it as one
  archive together with a script that switches it in on the server, and runs
  the migration (section 4).

Both ways need the configuration of section 2 and use the same scripts in
`tools/`.

## 1. What the hoster must provide

- PHP 8.4 with the extensions `pdo_mysql`, `mbstring`, `xml`, `ctype`, `iconv`
  and `fileinfo`. `intl`, `gd` and `exif` are not needed.
  `composer check-platform-reqs --no-dev` in the release directory lists the
  requirements of the packages. Ask for the patch level too: 8.4.28 is the
  minimum. It fixes, among other bugs, a request smuggling hole in PHP-FPM
  (CVE-2026-129289), see the
  [PHP 8.4 ChangeLog](https://www.php.net/ChangeLog-8.php).
- Apache 2.4, at least 2.4.71, with `AllowOverride All` for the release
  directory, so that the `.htaccess` files of the release are read:
  `public/.htaccess` switches on `mod_rewrite`, switches directory listings
  off (`Options -Indexes`, which needs `AllowOverride Options` like
  `Options -MultiViews`) and grants access to the document root, or asks for
  the password of the web client when one is configured (section 4), because
  the release root above it denies every request (next bullet). nginx needs the
  same rules in the server block; this document does
  not cover it. 2.4.71 fixes three security problems, among them a critical
  one in `mod_http2` (CVE-2026-119618), see the
  [Apache 2.4 vulnerability list](https://httpd.apache.org/security/vulnerabilities_24.html).
- The document root points at the uploaded `public/` directory, not at the
  release root. Everything else in the release must lie outside the document
  root. The build puts an `.htaccess` with `Require all denied` into the
  release root, into `var/` and into `var/images/`, so a document root that
  points at one of them by mistake answers `403` instead of delivering
  a file. These files and `public/.htaccess` switch directory listings off
  as well (`Options -Indexes`).
  Keep `public/` free of other directories, above all of directories named
  like API paths (`lists`, `items`, `bundles`, ...): Apache configurations
  that redirect requests for existing directories (the ddev default does it)
  answer such a request before `index.php` runs.
- MariaDB 10.x or MySQL 8 with one empty database in `utf8mb4`, on the current
  patch level. The database user needs the rights to create and alter tables,
  because the migrations create the schema. For MariaDB 10.11 that means
  10.11.20 or later: the
  [CVE list of MariaDB](https://mariadb.com/docs/server/security/cve/community-server.md)
  names the releases that fix each CVE, and 10.11.20 (2026-11-16) closes the
  13 CVEs published on 2026-10-20.
- `max_execution_time` of at least `WOCHENEINKAUF_LONG_POLL_SECONDS + 5`
  seconds (30 with the default of 25), and the FPM `request_terminate_timeout`
  and the Apache `TimeOut` at least as high. The long poll of the web shell
  (`GET /events` for an open list) keeps a request open for up to
  `WOCHENEINKAUF_LONG_POLL_SECONDS`.
- Enough PHP-FPM workers (`pm.max_children`) for the open tabs: every open long
  poll (`GET /events`) holds one worker for up to
  `WOCHENEINKAUF_LONG_POLL_SECONDS`. Measured in the staging project of section
  3 with `pm.max_children = 8`: with 7 long polls open, `healthz` and a write
  each answered in 0.03 s; with 8 open, both waited 24 s, until the long polls
  ended. The application therefore limits the number of open long polls
  (section 10): keep `WOCHENEINKAUF_EVENTS_TOTAL` at `pm.max_children - 4` or
  below, so that four workers stay free for the other requests.
- `post_max_size` of at least 5 MB plus some margin (the PHP default, 8M, is
  enough), and never `0`: `0` means no limit, and the JSON bodies of the API
  would then be unlimited too. Photos are sent as raw JPEG bodies of at most
  5 MB (`App\Config\Settings::MAX_IMAGE_BYTES`) with their own size check,
  not as form uploads, so `upload_max_filesize` does not matter. A smaller
  `post_max_size` makes PHP drop every larger body before the application
  reads it. The photo routes see the declared `Content-Length` and answer
  `413` `{"detail": "image too large"}` (`src/Http/PhpBodyLimit.php`). PHP
  logs a warning ("POST Content-Length of ... bytes exceeds the limit of
  ...") for every such photo before the application runs. Keep
  `display_errors` off in the hoster's PHP configuration as well:
  `public/index.php` switches it off for every request that runs without
  `APP_DEBUG=1`, but that comes too late for a warning that PHP prints before
  `index.php` runs, the one above for example. The ddev images have the
  setting on: there the warning ends up in front of the application's status
  line, and the answer becomes a `200` with the warning in front of the JSON
  body (measured in the staging project).
- A writable `var/` directory in the release: `var/cache` for the compiled
  container, `var/images` for the uploaded photos, `var/log` for logs.
- The installation directory is reachable over HTTPS. When `DEFAULT_URI` is
  an `https://` address, the build adds a redirect from HTTP to HTTPS to
  `public/.htaccess` (section 3). A proxy or CDN that terminates TLS must
  send `X-Forwarded-Proto: https` to Apache, otherwise the redirect never
  ends.
- A proxy or CDN of the hoster in front of Apache: put its IP addresses into
  `TRUSTED_PROXIES` (section 2), otherwise the rate limits count all visitors
  as one. The application logs a warning while `TRUSTED_PROXIES` is empty and
  the requests arrive from a private address (section 10).
- Worth asking for: `ServerTokens Prod` in the Apache configuration, so that
  the `Server` header of every response does not show the Apache version.

## 2. Configure the release

Copy the template and fill it in:

```sh
cp deploy/.env.production.local.example deploy/.env.production.local
```

The file is git-ignored (`deploy/.gitignore`). It has the form `KEY=VALUE`,
one variable per line. Values with spaces go in double quotes.

Mandatory:

| Variable | Value |
| --- | --- |
| `APP_ENV`, `APP_DEBUG` | `prod`, `0` |
| `APP_SECRET` | a random string of at least 32 characters, for example from `ddev exec php -r 'echo bin2hex(random_bytes(16));'` (32 hexadecimal characters). The build refuses a shorter one. |
| `DATABASE_URL` | `mysql://USER:PASSWORD@HOST:3306/DATABASE?serverVersion=VERSION&charset=utf8mb4`. `VERSION` is the MariaDB or MySQL version the hoster shows, for example `10.11.19-MariaDB`. URL-encode special characters in the password (`@` becomes `%40`, `:` becomes `%3A`, `#` becomes `%23`, `/` becomes `%2F`). |
| `TRUSTED_PROXIES` | empty when Apache reaches the client directly. When the hoster puts a proxy or CDN in front, list its IP addresses or ranges (comma separated). The rate limits count per client address and take the address from `X-Forwarded-For` only for the proxies listed here. |
| `DEFAULT_URI` | the public address, for example `https://www.example.org` |
| `WOCHENEINKAUF_API_PREFIX` | the path the whole application is mounted under. `/` when the release has its own domain. |
| `WOCHENEINKAUF_PRIVACY` | `on` together with `WOCHENEINKAUF_OPERATOR` (your name and address) and `WOCHENEINKAUF_CONTACT` (an e-mail address), or `off` when the privacy notice comes from `WOCHENEINKAUF_PRIVACY_FILE`. |
| `WOCHENEINKAUF_SETUP_TOKEN` | a random string of at least 32 characters that allows the migration endpoint, for example from `ddev exec php -r 'echo bin2hex(random_bytes(16));'` (32 hexadecimal characters). The build refuses a shorter one. It is cleared after the setup, see section 6. |

Optional:

| Variable | Value |
| --- | --- |
| `WOCHENEINKAUF_HTPASSWD_FILE` | empty, the default: the web client is open. The absolute path of the password file on the server, outside `public/` (for example the installation directory and `/.htpasswd`), puts the web client behind a password. The API stays open. See section 4, "Password for the web client". |

The other variables in the template carry the application defaults. Remove the
`#` in front of a variable to change it.

Three settings matter on small hosting packages:

- `WOCHENEINKAUF_LONG_POLL_SECONDS` (default 25): every open web shell holds a
  PHP worker for this long. With few workers (small packages often allow only
  a handful), a few open tabs block the site for everybody. A value of 10 or
  lower helps; lower `max_execution_time` accordingly.
- `WOCHENEINKAUF_EVENTS_PER_LIST` (default 4) and `WOCHENEINKAUF_EVENTS_TOTAL`
  (default 0, off): the long polls (`GET /events`) that one list, and all
  lists together, may have open at the same time. Every open poll holds one
  PHP worker. A poll above a limit gets `429` with a `Retry-After` header, and
  the web client waits that long before it polls again. Keep
  `WOCHENEINKAUF_EVENTS_TOTAL` at `pm.max_children - 4` or below (see
  section 1).
- `WOCHENEINKAUF_IMAGES` (default `%kernel.project_dir%/var/images`): the
  directory must lie outside the document root. The build refuses a path
  inside `public/`, and inside `app/`, `bin/`, `config/`, `src/` and
  `vendor/`: a deployment replaces these directories as a whole (section 4).
  When every release gets its own directory on the server (section 5), point
  it to a directory outside the release directories, for example
  `/INSTALLATION_DIR/images`: the photos are then still found after the
  switch to the new release. The default works for a deployment that replaces
  the entries of one directory, because `var/` stays.

## 3. Build the release

```sh
make release
```

The Make target runs `ddev exec php tools/build-release.php`. The script:

1. checks its input: the configuration file must exist and have a valid
   syntax, `composer.json` and `composer.lock` must be readable, and the web
   client must be built (see the next point).
2. requires the built web client in `app/web/`. Run `make build` first when
   you changed the web client, or pass `--build-web` to
   `tools/build-release.php`. Without `--build-web`, a warning names the
   sources that are newer than the build, because the release would ship
   that outdated client.
3. installs `vendor/` for production (`composer install --no-dev`) in a
   temporary copy, so the development `vendor/` stays untouched.
4. checks the configuration with the rules the application applies on boot
   (`App\Config\SettingsFactory`, `App\Privacy\PrivacyNotice`), loaded from
   the release. A release that would fail on the server with a
   `ConfigurationException` is never built. The message says what to change.
   A non-empty `WOCHENEINKAUF_SETUP_TOKEN` or an `APP_SECRET` shorter than 32
   characters is refused as well.
5. copies the application files, writes `.env.local.php` (mode `600`) with
   every variable of the configuration file, and writes a `RELEASE` file with
   the build date, the git commit, the state of the git tree, the path of the
   configuration file and a `web:` line. That line is the SHA-256 over the
   paths and contents of the files in `app/web/`: two releases with the same
   `web:` line carry the same web client.
6. puts an `.htaccess` with `Require all denied` and `Options -Indexes` into
   the release root, into `var/` and into `var/images/`, and adds the redirect
   from HTTP to HTTPS to `public/.htaccess` when `DEFAULT_URI` is an
   `https://` address.
7. writes the password file of the web client when one is configured: the
   content of the environment variable `WOCHENEINKAUF_HTPASSWD` becomes
   `.htpasswd` in the release root (mode `644`), and the `Require all granted`
   line of `public/.htaccess` is replaced by the rules that ask for the
   password on every path but the API (section 4, "Password for the web
   client").

The result is `var/release`. The script prints the file count and the size.
Options: `--env-file=<file>` and `--out=<dir>` (inside `var/`). `--env-only`
writes `.env.local.php` into an existing release directory, after the same
checks (section 4, "Rotate a secret"), and the password file of the web client
with its rules when the password is configured. `--help` lists the options.

`var/release` holds `.env.local.php` with all secrets. Do not commit it, do
not send it to anybody and delete old copies.

### Check the release locally

`make release-stage` runs the release the way the hoster does, with Apache 2.4
and php-fpm, in a second ddev project:

1. `make release` builds `var/release`, which is copied to `var/stage/app`
   (git-ignored, it holds the same `.env.local.php`). The staging project is
   configured by [deploy/stage/config.yaml](../deploy/stage/config.yaml):
   document root `app/public`, MariaDB 10.11.
2. `ddev start` starts the project `wocheneinkauf-api-stage`. Its database is
   dropped and created empty, so every run starts from scratch.
3. The first setup of section 6 runs with curl: `GET /healthz` must answer
   `503 schema_outdated`, `POST /setup/migrate` with the setup token from
   `deploy/.env.production.local` must answer `200`, then `GET /healthz` must
   answer `200`. Any other answer stops the target with a message.
4. The target prints the Apache version, `pm.max_children`,
   `max_execution_time`, `upload_max_filesize`, `post_max_size` and the Apache
   `Timeout` of the staging container.

The site is then served at <https://wocheneinkauf-api-stage.ddev.site>. Open
it in a browser, create a list, upload a photo and open the privacy page: a
deep link like `/privacy` must reach `index.php` through the rewrite rules of
`public/.htaccess`. Two more checks belong to every release:
`GET /index.php/info` answers the API's `404` and not a redirect, and
<http://wocheneinkauf-api-stage.ddev.site/healthz> answers `308` with a
`Location` that starts with `https://`. `make release-stage` can be repeated
at any time. `make release-unstage` stops the project and removes its
containers.

`make release-stage WEB_PASSWORD=1` builds the release for the stage with the
password for the web client on (section 4, "Password for the web client").
The target builds with a copy of `deploy/.env.production.local` that has the
line `WOCHENEINKAUF_HTPASSWD_FILE` for the stage, so the file itself stays as
it is. The login on the stage is `e2e` with the password `e2e`. `make
test-e2e WEB_PASSWORD=1` then runs the tests of the password
(`tests/E2E/WebPasswordTest.php`) as well; without the variable they are
skipped.

`make test-e2e UNPACK=1` runs the archive deployment of the pipeline against
the stage as well (`tests/E2E/UnpackWorkflowTest.php`): it packs the release
of the stage, puts the archive and the script into the stage directory,
switches the release in over HTTPS, rolls back and deploys again. The stage
ends with its own release.

The release takes `DATABASE_URL` from `.env.local.php`. The staging project
sets the environment variable `DATABASE_URL` to its own database, and an
environment variable wins over the file, so the configured database is never
touched. The numbers in section 1 come from this project.

The workflow tests run against this server too: `make test-e2e` runs them
from the main container (see the README). The suite creates 10 lists, the
creation limit of one hour, so run it on a fresh staging database or empty
the buckets first:
`ddev exec -p wocheneinkauf-api-stage -s db mysql -uroot -proot db -e "TRUNCATE rate_buckets"`.

To check the rate limit across the php-fpm workers, add
`WOCHENEINKAUF_RATE_WRITES_PER_MINUTE=3` to the `web_environment` list of
`var/stage/.ddev/config.yaml`, restart the project
(`ddev restart wocheneinkauf-api-stage`) and run
`make test-e2e E2E_WRITE_LIMIT=3 E2E_FILTER=parallel` (only the parallel
case, the other cases need the normal limit): exactly 3 of 8 parallel writes
must pass. Copy `deploy/stage/config.yaml` back afterwards.

## 4. Deployment with GitHub Actions

GitHub Actions runs three workflows on the repository
[cabi/wocheneinkauf-api](https://github.com/cabi/wocheneinkauf-api). They call
the same scripts as the sections below: `tools/build-release.php` builds the
the same scripts as the sections below: `tools/build-release.php` builds the
release, `tools/deploy-ftp.sh` uploads the archive and the script,
`tools/unpack.php` switches the release in on the server and
`tools/trigger-migration.sh` runs the migration.

| Workflow | Runs | What it does |
| --- | --- | --- |
| `ci.yml` | on every push to a branch and on every pull request | calls `build.yml` for the environment `test`: the tests and a release built with dummy values, so no secret is needed |
| `deploy.yml` | on every pushed tag `v…` | calls `build.yml` for the environment `production`, writes `.env.local.php` from the secrets, packs the release into one archive, uploads the archive and the script that switches it in, and runs the migration |
| `deploy.yml` | started by hand with the target `null` | builds the release and prints the upload, the request of the unpack script and the migration in the job summary, without touching the server |
| `deploy.yml` | started by hand with the target `ftp` | the same as a pushed tag |
| `deploy.yml` | started by hand with the target `rollback` | uploads the unpack script alone and calls it: it switches the previous release back in. Without the build and without the migration (section 8) |
| `build.yml` | only called by the two workflows above | runs the tests against a MariaDB 10.11, then builds the release, removes `.env.local.php` and keeps the release for 7 days as the artifact `release` |

The test group `e2e` needs a running server and does not run on GitHub. It runs
locally with `make test-e2e`, against the stage after `make release-stage`.

The artifact carries no secrets. The repository is public, so `build.yml`
deletes `.env.local.php` right after the build, and the job `deploy` of
`deploy.yml` writes the file again with `php tools/build-release.php
--env-only`, from the secrets, after the download. `--env-only` runs the checks
of the full build. It writes the env file and, when the password is
configured, the password file of the web client (see below).

### The upload window

The pipeline uploads two files into `FTP_REMOTE_DIR`: the archive
`release.zip` and the script `public/unpack-<32 hex>.php`, a copy of
[tools/unpack.php](../tools/unpack.php) with the hash of the deployment token
and the checksum of the archive filled in. It then calls the script over
HTTPS. The script checks the token and the checksum, extracts the archive
into `.release-new` and replaces the top-level entries of the installation
one by one: `app/`, `bin/`, `config/`, `src/` and `vendor/` first, then the
files in the root (`.env.local.php`, `.htaccess`, `.htpasswd` when the web
client has a password, `composer.json`, `composer.lock`, `LICENSE`,
`RELEASE`), then `public/` as the last one. A directory or a file of the
earlier release that the new release no longer has is moved away as well.
Everything else in `FTP_REMOTE_DIR` stays, for example `logs/` or
`.well-known/`, so `FTP_REMOTE_DIR` can be the root of the FTP account when
the document root points at its `public/`.
`public/` is the document root and is never renamed or replaced as a whole:
the script swaps its entries one by one, so Apache keeps serving from it.
`var/` stays where it is, with the photos, the logs and the cache: the script
only copies the `.htaccess` files of the archive over the existing ones. That
is the installation of section 5 whose document root does not change. When
every release gets its own directory and the document root has to be switched
(section 5), upload by hand: the workflow replaces the entries of one
directory and runs the migration right after the switch.

The previous release moves to `.release-old`: its directories and root files
whole, and a copy of every file it had in `public/`. Only the files a release
owns are moved, that is `.env.local.php`, `.htaccess`, `.htpasswd`,
`composer.json`, `composer.lock`, `LICENSE` and `RELEASE`; any other file in
the root stays. One previous release is kept; the next deployment removes it.
The lock file `.release.lock` keeps a second deployment out while one runs:
the script answers `409 {"detail": "another deployment is running"}`. The
file stays and is empty.

The archive is about 5 MB. The upload of the two files takes about a minute,
where the upload of some 3,000 single files took 99 minutes, and the switch
takes well under a second. A request that arrives during the switch can
answer `404` or `500` once. When the release brings a new migration, API
requests answer `503 {"detail": "schema_outdated"}` from the switch until the
migration step has run, because the application refuses to serve data on a
schema that is not current. The web shell and the migration endpoint stay
available. Without a new migration, the API answers again right after the
switch. The first request then builds the cache (see "Cut a release").

The switch is the step that can fail half way. The script then stops, leaves
`.release-old` as it is and answers `500` with a `step` that names the failed
operation. Start the workflow Deploy with the target `rollback` (section 8):
it puts the previous release back. The script deletes itself after every
request that carried the right token. A run that fails before that request
leaves `release.zip` and `public/unpack-*.php` on the server: the last step
of the workflow removes both, and when that fails too, remove them by hand
over FTPS. The next deployment overwrites a leftover archive and removes a
leftover `.release-new` by itself.

### Secrets and variables

The values come from the GitHub environment `production` (repository settings,
Environments). The release build refuses an empty `APP_SECRET` and an empty
setup token, so a missing secret fails the run before anything reaches the
server.

| Secret | Content, as in section 2 |
| --- | --- |
| `APP_SECRET` | at least 32 random characters, for example from `ddev exec php -r 'echo bin2hex(random_bytes(32));'` |
| `WOCHENEINKAUF_SETUP_TOKEN` | at least 32 random characters, from the same command |
| `DATABASE_URL` | the address of the production database, for example `mysql://USER:PASSWORD@HOST:3306/DATABASE?serverVersion=10.11.19-MariaDB&charset=utf8mb4` |
| `FTP_HOST` | `ftp://HOST` (explicit FTPS on port 21), `ftps://HOST` (implicit FTPS on port 990) or `sftp://HOST`. A host without a scheme is refused: plain FTP would send the password and the env file unencrypted |
| `FTP_USER` | the user name of the FTP account |
| `FTP_PASSWORD` | the password of the FTP account |
| `WOCHENEINKAUF_HTPASSWD` | optional: the content of the password file of the web client, one line `USER:HASH` per user from `docker run --rm httpd:2.4-alpine htpasswd -nbBC 10 USER PASSWORD`. The password is on when `WOCHENEINKAUF_HTPASSWD_FILE` is set as well ("Password for the web client") |
| `WOCHENEINKAUF_DEPLOY_TOKEN` | at least 32 random characters, from the same command or `openssl rand -hex 32`. The unpack script on the server (section 4, "The upload window") accepts only a request with this token. The script holds the hash of the token, not the token |

The variables are optional. An empty or missing variable keeps the value of
`deploy/.env.production.local.example`. Every optional setting of the template
is set the same way, by a variable with its name: the template has the setting
commented out, and a set variable writes it into the env file.

| Variable | Content, as in section 2 |
| --- | --- |
| `DEFAULT_URI` | the address of the site, for example `https://www.example.org` |
| `WOCHENEINKAUF_PRIVACY` | optional: `off` when the site serves no privacy notice (section 2). Unset keeps the `on` of the template |
| `WOCHENEINKAUF_OPERATOR` | optional: the operator named in the privacy notice. Required while the notice is on |
| `WOCHENEINKAUF_CONTACT` | optional: the contact address named in the privacy notice. Required while the notice is on |
| `WOCHENEINKAUF_API_PREFIX` | the API prefix, usually `/` |
| `TRUSTED_PROXIES` | the proxies that terminate TLS |
| `FTP_REMOTE_DIR` | the installation directory on the server, for example `/INSTALLATION_DIR`. Default `/`, the top directory of the FTP account |
| `WOCHENEINKAUF_EVENTS_TOTAL` | optional: the long polls all lists together may have open, `pm.max_children - 4` or below (section 1). Unset keeps the default of the template |
| `WOCHENEINKAUF_HTPASSWD_FILE` | optional: the absolute path of the password file on the server, outside `public/`, for example `/INSTALLATION_DIR/.htpasswd`. The password is on when the secret `WOCHENEINKAUF_HTPASSWD` is set as well |

`tools/render-production-env.php` writes these values into a copy of the
template, and the workflow builds that copy. The script overwrites its target
file. On a machine whose `deploy/.env.production.local` is filled in by hand,
pass another target: `php tools/render-production-env.php
deploy/.env.production.local.example /tmp/env.production.local`.

### Password for the web client

The web client (the shell, its assets, the service worker and the icons) can
ask for a password, while every path of the API stays open, because the
Android app and the CLI send no password. The password is off by default:
nothing changes for an installation that does not configure it.

What the password does and what it does not:

- The API stays open. Anybody who knows the address can use the API within
  the rate limits, exactly as the apps do. The password protects the web
  client, not the data.
- A share link opened in a browser asks for the password as well, because
  the page belongs to the web client. The "Open in Android app" button
  appears only after the page loaded.
- The one-time script of a deployment with GitHub Actions
  (`unpack-` and 32 hex digits, in `public/`) needs no password: it carries
  a token of its own, answers `403` without it and deletes itself. A path
  with another name still asks for the password.
- This exception is part of the rules that the release build writes into
  `public/.htaccess`. A server whose rules come from a release before 1.0.4
  keeps the script out: the deployment stops with `401` before anything
  changes. Add the `SetEnvIf` line for `unpack-` once by hand next to the
  other `SetEnvIf` line there (with the API prefix in front), as it was done
  for this server.
- An unknown path asks for the password too: the web client is protected by
  default, the paths of the API are the exception.
- The folder protection of the hoster is the wrong tool: it locks the API as
  well, so the apps stop working. Use this password instead.
- Choose a long password. The password file holds a bcrypt hash, and a weak
  password is cracked quickly once somebody gets the file.

Create the password file with:

```sh
docker run --rm httpd:2.4-alpine htpasswd -nbBC 10 USER PASSWORD
```

The command prints one line, `USER:` followed by the hash. Put the line into
the secret `WOCHENEINKAUF_HTPASSWD`, one line per user, and the path of the
file on the server into the variable `WOCHENEINKAUF_HTPASSWD_FILE`, for
example the installation directory and `/.htpasswd` (next to
`.env.local.php`, outside `public/`). The build refuses a path inside
`public/` and a content that is not a password file. The release artifact
carries no password file: the deployment job adds it with `--env-only`, like
`.env.local.php`, and the upload puts it next to the env file with mode
`644`.

To rotate the password, put a new line into the secret and tag a release.
To remove the password, empty the variable and deploy again.

By hand: create the file with the command above, upload it into the release
root with mode `644` and set `WOCHENEINKAUF_HTPASSWD_FILE` in
`deploy/.env.production.local` (section 2) before `make release`.

### Cut a release

1. Wait for the CI run of the commit on `main` to pass.
2. Tag the commit and push the tag:

   ```sh
   git tag v1.2.0
   git push origin v1.2.0
   ```

3. Open the run of the workflow Deploy under Actions. The jobs test the
   commit, build the release, upload the archive and the script, switch the
   release in and run the migration. The deployment job fails when `GET
   /healthz` does not answer `200` after the migration.

Only one deployment runs at a time. A second tag waits for the first one,
and the unpack script refuses a request that reaches it while another
deployment holds the lock (section 4, "The upload window").

A release from the pipeline differs from a release built on your machine:

- The setup token is only on the server while the job runs. The job renders the
  env file with the token for the migration and, as its last step, renders it
  again without the token and uploads `.env.local.php` alone: the setup endpoint
  answers `404` again as soon as the job has finished (section 6, step 6). Only
  a job that fails between the upload and that step leaves the token behind.
- It has no warm cache. The unpack script deletes `var/cache/prod` of the
  previous release, and the first request after the switch builds the cache
  again, which takes a few seconds (section 7, step 4).

### Null deployment

A manual run of Deploy with the target `null` (Actions, Deploy, Run workflow)
builds the release with the production values and prepares the unpack script.
The job summary of the job `deploy` lists the lftp commands with the password
hidden, the size of the archive, the request of the unpack script with the
token hidden, and the two requests of the migration with the token hidden.
Nothing is uploaded, no script runs and no migration runs.

`tools/deploy-ftp.sh --dry-run` and `tools/trigger-migration.sh --dry-run`
print the upload and the migration on your machine. The variables are those of
the tables above.

### Without the pipeline

When GitHub Actions is unavailable, do both steps by hand. Build and upload the
release as in sections 3 and 5: `make release` builds it on your machine from
`deploy/.env.production.local`, and you upload `var/release` with an SFTP or
FTPS client. Then run the migration as in section 6, step 3, or let the script
send the requests of that step. The token comes from a hidden prompt, so it is
neither on the command line nor in the history of the shell:

```sh
read -rs -p 'Setup token: ' WOCHENEINKAUF_SETUP_TOKEN; echo
export WOCHENEINKAUF_SETUP_TOKEN
WOCHENEINKAUF_BASE_URL=https://YOUR_DOMAIN tools/trigger-migration.sh
unset WOCHENEINKAUF_SETUP_TOKEN
```

`WOCHENEINKAUF_API_PREFIX` is optional, the default is `/`. With `--dry-run`
the script prints the requests instead of sending them.

### Rotate a secret

To change `APP_SECRET`, `WOCHENEINKAUF_SETUP_TOKEN` or another value, update
the secret (or the variable) in the GitHub environment `production`, then
start the workflow Deploy by hand on the current tag with the target `ftp`.
The run builds that version again with the new values, uploads the release and
runs the migration, which changes nothing when the schema is current.

To replace the env file of a release on your machine only, update
`deploy/.env.production.local` by hand or render it from the environment with
`tools/render-production-env.php`, then write the file into a release that
`make release` built before:

```sh
ddev exec php tools/build-release.php --env-only --env-file=deploy/.env.production.local
```

Upload `var/release/.env.local.php` into the release directory on the server
and replace the old file. A manual run of Deploy with the target `null` prints
the commands of the upload and the migration.

### Protection rules

The GitHub environment `production` has no protection rule yet. A rule such as
required reviewers can be added later under Settings, Environments. The
workflows need no change for it: every deployment waits for the approval.

## 5. Upload by hand

Upload over SFTP or FTPS, never over plain FTP: `.env.local.php` carries the
database password, `APP_SECRET` and the setup token, and a replaced `index.php`
or `vendor/` file gives an attacker control over the server. Use a client in
binary mode that shows hidden files, or `.env.local.php`, `.htaccess` and
`public/.htaccess` are easy to miss. A release with a password for the web
client has a `.htpasswd` in its root as well: it belongs to the release root
too, with mode `644` (section 4, "Password for the web client").

Upload the **contents** of `var/release` into a fresh directory on the server,
for example `/INSTALLATION_DIR/releases/2026-12-07`. `/INSTALLATION_DIR` is
the directory the hoster gave you for the site, often called `httpdocs/`,
`public_html/` or `www/`. Create the release directory when the client does
not. Upload in this order:

1. `vendor/`
2. `src/`
3. `config/`
4. `app/web/`
5. `bin/`
6. the files in the root: `.htaccess`, `composer.json`, `composer.lock`,
   `LICENSE`, `RELEASE`, `.env.local.php`
7. `public/` last

Then point the document root at the `public/` directory of the new directory.
The previous release directory stays untouched for the rollback (section 8),
and a request that arrives during the upload still gets the previous release.

When the hoster does not let you change the document root, upload into the
directory of the running release instead. Requests that arrive during the
upload can fail until `vendor/` and `src/` are complete, because the running
application loads classes from both. Upload at a quiet time. The site is
consistent again when the last file is there. The way with the archive,
described below, switches the release in one step instead.

`var/cache`, `var/log` and `var/images` are empty in the release, and most FTP
clients do not upload empty directories. The application creates a missing
directory itself when PHP may write in the directory above: `var/` and
`var/cache/prod` with the first request (measured in the staging project),
`var/images` with the first photo, `var/log` with the first log entry (section
8). Files can be `644` and directories `755`. `.env.local.php` is
`600` after the build and should stay there: it holds `APP_SECRET`, the
database password and the setup token. Check the mode after the upload, an FTP
client may create the file with `644`; set it to `600` in the client's
permissions dialog when needed. PHP reads the file without problems when the
hoster runs PHP as your FTP user (the usual FPM pool per account). When the
hoster runs PHP as a different user, ask how PHP is meant to read your files
before you widen the mode.

### Upload as one archive

The way of the pipeline (section 4, "The upload window") works by hand too.
It is the better choice when the document root cannot change: the release is
switched in one step instead of file by file. Nothing has to be installed on
the server. You need the deployment token (`WOCHENEINKAUF_DEPLOY_TOKEN`,
section 4) and `curl`.

1. Pack the release and prepare the script. The name of the script is up to
   you, `unpack-` followed by random hex digits, so that nobody else can call
   it:

   ```sh
   cd var/release && zip -qr -y ../release.zip . && cd ../..
   read -rs -p 'Deployment token: ' WOCHENEINKAUF_DEPLOY_TOKEN; echo
   script="var/unpack-$(openssl rand -hex 16).php"
   ddev exec "WOCHENEINKAUF_DEPLOY_TOKEN='$WOCHENEINKAUF_DEPLOY_TOKEN' php tools/prepare-unpack.php $script var/release.zip"
   ```

   `tools/prepare-unpack.php` copies `tools/unpack.php`, fills in the hash of
   the token and the checksum of the archive, and prints the name of the
   script. Without the archive path it prepares the script for a rollback
   (section 8). The last command runs PHP in ddev, like every command of this
   project. With PHP on your machine, put
   `WOCHENEINKAUF_DEPLOY_TOKEN="$WOCHENEINKAUF_DEPLOY_TOKEN"` before `php`.
2. Upload `var/release.zip` into the installation directory and the script
   into its `public/` directory.
3. Call the script and read its answer:

   ```sh
   printf '{"token":"%s","mode":"deploy"}' "$WOCHENEINKAUF_DEPLOY_TOKEN" \
       | curl -sS --request POST --header 'Content-Type: application/json' -d @- \
           https://YOUR_DOMAIN/$(basename "$script")
   unset WOCHENEINKAUF_DEPLOY_TOKEN
   ```

   The token goes through the pipe: it is neither on the command line nor in
   the history of the shell.

   `{"ok":true,…}` reports the lines of the new `RELEASE` file and the entries
   that were switched. Every other answer names the problem in `detail`. The
   script deletes itself. Remove `release.zip` on the server.
4. Run the migration as in section 6, step 3, and check `healthz`.

For a rollback, prepare the script without the archive, upload it into
`public/` and send `"mode":"rollback"`.

Optional, scripted: [tools/deploy-ftp.sh](../tools/deploy-ftp.sh) uploads the
two files with [lftp](https://lftp.yar.ru/), like the pipeline does. lftp
speaks explicit FTPS (`ftp://HOST`, port 21), implicit FTPS (`ftps://HOST`,
port 990) and SFTP (`sftp://HOST`, with your SSH keys or a password prompt).
The three `ftp:ssl-*` settings refuse a server without TLS and protect the
data connection, which carries the archive with the env file in it. The
connection data comes from the environment: `FTP_HOST` with its scheme,
`FTP_USER`, `FTP_PASSWORD`, and optionally `FTP_REMOTE_DIR` (default `/`, the
root of the FTP account). lftp reads the password from the environment, so
the password is not on the command line. The script stops with an error after
about half a minute when the server is unreachable. lftp keeps the names of
the local files, and the unpack script expects `release.zip` in the
installation directory, so the archive must have that name:

```sh
tools/deploy-ftp.sh --archive var/release.zip var/unpack-….php
```

`tools/deploy-ftp.sh --cleanup unpack-….php` removes the archive and the
script on the server after a run that failed before the script could delete
itself. `--dry-run` prints the commands and the size of the files without
connecting. `--env-only` uploads `.env.local.php` alone (section 4, "Rotate a
secret").

## 6. First setup

1. Create the database in the hoster's panel: MariaDB (or MySQL), character
   set `utf8mb4`. Note the host, the name, the user, the password and the
   server version. They belong in `DATABASE_URL` before the release is built.
2. Open `https://YOUR_DOMAIN/healthz`. The answer `503 {"detail": "schema_outdated"}`
   means the application runs and reaches the database, and only the tables
   are missing. A `500` here points to `DATABASE_URL` (wrong credentials,
   wrong database name) or to a missing PHP extension; the reason is in the
   log file, see section 9. A `404` means the document root does not point at
   `public/` or `WOCHENEINKAUF_API_PREFIX` is wrong. A `403` means the document
   root points at the release root instead of its `public/` directory.
3. Run the migrations once from a shell (bash or zsh). The commands read the
   token from a hidden prompt: the token is neither on the command line (where
   the process list shows it) nor in the history of the shell.

   ```sh
   printf 'Setup token: '; IFS= read -rs TOKEN; echo
   printf '{"token": "%s"}' "$TOKEN" \
     | curl -sS -X POST -H 'Content-Type: application/json' -d @- https://YOUR_DOMAIN/setup/migrate
   unset TOKEN
   ```

   The path starts with `WOCHENEINKAUF_API_PREFIX`. The endpoint answers:

   | Status | Body | Meaning |
   | --- | --- | --- |
   | 200 | `{"ok": true, "migrations": N}` | N migrations ran. The schema is current. |
   | 401 | `{"detail": "unauthorized"}` | the token does not match `WOCHENEINKAUF_SETUP_TOKEN`. |
   | 404 | `{"detail": "Not Found"}` | `WOCHENEINKAUF_SETUP_TOKEN` is empty, or the path is wrong. |
   | 429 | `{"detail": "rate_limited"}` | more than 30 wrong tokens per minute from one address. Try again after the `Retry-After` seconds. |
   | 500 | `{"detail": "migration failed"}` | a migration failed. The reason is in the log file (section 9), usually a missing privilege of the database user. |

   The endpoint needs only the token in the JSON body. It runs the migrations
   inside the request, so the server needs neither a console nor cron
   (`src/Setup/MigrationService.php:15-18`). A wrong token counts in the
   `not_found` rate limit (`WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE`, 30 per
   client address and minute), so guessing the token gets `429`; a right token
   is not counted (`src/Controller/SetupController.php`). Every rejected request
   is logged as a warning, without the token and the address (section 9). The
   build refuses a non-empty token shorter than 32 characters. The answers of
   the endpoint carry `Cache-Control: no-store` (`src/Http/NoStoreListener.php`).
   [tools/trigger-migration.sh](../tools/trigger-migration.sh) sends the same
   request and checks `healthz` afterwards. Section 4, "Without the pipeline"
   shows the call; `tools/trigger-migration.sh --dry-run` prints the
   requests without sending them.

4. Open `https://YOUR_DOMAIN/healthz` again: `200 {"ok": true}`.
5. Open `https://YOUR_DOMAIN/` in a browser. The first request builds the
   compiled container in `var/cache/prod` and takes a few seconds. Then the
   web shell appears and you can create a list.
6. Clear the setup token, right after the migration and before the site goes
   live. GitHub Actions does this as the last step of the job (section 4); by
   hand: the token stays valid until it is removed from `.env.local.php`. With
   an empty `WOCHENEINKAUF_SETUP_TOKEN` the endpoint answers `404` and no
   migration can be triggered. Either set `WOCHENEINKAUF_SETUP_TOKEN=` in
   `deploy/.env.production.local`, run `make release` and upload only
   `.env.local.php`, or change the line in `.env.local.php` on the server to
   `'WOCHENEINKAUF_SETUP_TOKEN' => '',`. A change of `.env.local.php` takes
   effect with the next request; the cache does not have to be deleted for
   it. `DATABASE_URL` and `TRUSTED_PROXIES` are read at runtime as well. Only
   `WOCHENEINKAUF_API_PREFIX` is compiled into the cache: a changed prefix
   needs `var/cache/prod` deleted, the next request builds it again.

## 7. Updates
With GitHub Actions, steps 2 to 6 are one pushed tag (section 4).

1. The release directory on the server stays as it is for the rollback
   (section 8). Rename `var/release` to `var/release-YYYY-MM-DD` before the
   next build to keep the built directory on your machine too. A deployment
   with the archive keeps the previous release in `.release-old` by itself.
2. `make release` (and `make build` first when the web client changed).
3. Upload into a fresh release directory and point the document root at its
   `public/` directory, as in section 5, or switch it in as one archive
   (section 5, "Upload as one archive").
4. Nothing to delete: the new release directory has no `var/cache/prod` yet,
   the first request builds it. When you uploaded into the directory of the
   running release instead, delete `var/cache/prod` first: the compiled
   container refers to the files of the previous release. The unpack script
   does that itself.
5. Run `setup/migrate` again when the release notes announce a migration.
   Until then, the API answers `503 schema_outdated` and the web shell shows
   no data. Set the setup token for this step; the job clears it afterwards
   (section 4).
6. Check `healthz`.

## 8. Rollback

Point the document root back at the `public/` directory of the previous
release and check `healthz`. Nothing has to be uploaded: the previous release
still has its compiled container in `var/cache/prod`. The `.env.local.php` of
the previous release has an empty setup token when its job finished (section
4); a job that failed between the upload and the clearing step leaves the
token in the file: blank it there first (section 6, step 6), otherwise the
rollback switches the setup endpoint on again. When the document root cannot
be changed, upload the kept
`var/release-YYYY-MM-DD` directory as in section 5 instead, delete
`var/cache/prod` and check `healthz`.

With the pipeline (section 4), start the workflow Deploy by hand with the
target `rollback`. The run needs no build: it prepares the unpack script for
a rollback, uploads it alone and calls it. The script puts the entries of
`.release-old` back one by one, in the order of the deployment, moves what it
replaces to `.release-failed` and removes both directories when it is done.
After a deployment that stopped half way it puts back only what
`.release-old` holds: the entries that deployment never moved are the
previous release already and stay. `var/` stays. No migration runs and the
setup token stays as the restored
`.env.local.php` has it. The restored release has no warm cache: the rollback
deletes `var/cache/prod` and the first request builds it again. By hand, the
script prepared without an archive does the same (section 5, "Upload as one
archive").

A rollback needs the release from before the last deployment that switched
one in: `.release-old` holds that release, and every deployment removes the
one before it. When `.release-old` is gone, or when the release to undo
brought a migration, deploy the previous tag again instead: start the
workflow Deploy by hand on the previous tag with the target `ftp`. The run
builds that version with the secrets that are set now, uploads it and runs
its migrations.

A rollback restores the code, not the database schema: the migrations only run
forward. Roll back only to a release that needs no older schema, that is, a
release from before the first migration you ran after it.

## 9. Logs

Production logs go to files in `var/log` of the release
(`config/packages/monolog.yaml`, handler `nested`): one file per day,
`prod-YYYY-MM-DD.log`, kept for 14 days, with mode `600`. The lines are JSON.
An entry of level `warning` or higher is written together with the last 50
records of the same request. Responses `404` and `405` are not logged.
Deprecations go to a second file, `prod-deprecation-YYYY-MM-DD.log`.

The application creates `var/log` with the first entry, so `var/` must be
writable by PHP (section 1). Read the files over SFTP or FTPS (section 5); a
hoster's file manager shows them too. The entries hold exception messages,
which can contain data of a request. The mode `600` keeps the files from the
other accounts of the server.

The error output of the PHP process still carries the messages of PHP itself:
a syntax error in a file, a missing extension at startup, a worker that ran
into `max_execution_time`, and PHP warnings that no code catches, such as the
one about `post_max_size` (section 1). The hoster's panel shows this output
as the error log of the domain, often a file `error_log` in the installation
directory or under `logs/`.

A failed cleanup pass writes one `cleanup failed` entry with the exception. The
failed pass counts as a run, so the next pass follows at the next interval and
not with the next response (`src/Cleanup/CleanupService.php:32-47`). A database
with a pending migration gets no pass and therefore no such entry
(`src/Cleanup/CleanupTerminateListener.php:24-26`, `tests/Api/CleanupCadenceTest.php:301-319`).

An entry `You have requested a non-existent parameter` right after the database
credentials were changed means that `DATABASE_URL` is read with a parameter
prefix again: the container then reads the `%XX` of an encoded password as the
name of a parameter (`config/packages/doctrine.yaml`,
`tests/Api/DatabaseUrlTest.php`). Every path answers `500` in that case, and
the terminate phase fails the same way, so the body is printed twice.

## 10. Cleanup, long polling and rate limits

- No cron job is needed. The cleanup (expired share bundles, old undo receipts,
  empty and idle lists, orphaned photos) runs after a response, in a
  `kernel.terminate` listener. At most one pass runs per
  `WOCHENEINKAUF_CLEANUP_INTERVAL_MINUTES` for the whole installation: the time
  of the last pass is stored in the database, so all PHP workers share one
  schedule (`src/Cleanup/CleanupSchedule.php:9-19`,
  `src/Cleanup/CleanupTerminateListener.php:15-27`). The cleanup also runs when
  the site has few visitors, as long as somebody opens it.
- Each open long poll (`GET /events` for an open list) occupies one PHP
  worker for up to `WOCHENEINKAUF_LONG_POLL_SECONDS`. Keep the value low on
  small packages (see section 2) and match `max_execution_time` and
  `pm.max_children` (see section 1). The application limits how many long
  polls may be open: `WOCHENEINKAUF_EVENTS_PER_LIST` per list (default 4) and
  `WOCHENEINKAUF_EVENTS_TOTAL` for all lists together (default 0, off). A
  poll above a limit gets `429` with a `Retry-After` header, and the web
  client waits that long before it polls again. Measured in the staging
  project with `pm.max_children = 8` and no total limit: 8 open polls made
  every other request wait 20 to 25 s. Set `WOCHENEINKAUF_EVENTS_TOTAL` to
  `pm.max_children - 4` or below.
- The rate limits (`WOCHENEINKAUF_RATE_*`) apply per client address. A request
  above the limit gets `429` with a `Retry-After` header. The address is
  read from `X-Forwarded-For` only for the proxies in `TRUSTED_PROXIES`. An
  empty `TRUSTED_PROXIES` behind a hoster proxy makes all visitors share one
  address, so the limits apply to all of them together. A `TRUSTED_PROXIES`
  that lists proxies nobody controls lets clients forge their address. The
  application writes a warning to the log file (section 9), once per PHP
  process, while `TRUSTED_PROXIES` is empty and the requests come from a
  private address,
  which is what a hoster proxy looks like (section 1). Measured in the staging
  project, which sits behind the ddev router
  with an empty `TRUSTED_PROXIES`: all visitors shared one address, and the
  eleventh list creation of an hour got `429`, whoever sent it.

## 11. Security notes

- All secrets are in `.env.local.php`, outside the document root, with mode
  `600`. The web server cannot deliver it: with the document root set
  correctly, `public/.htaccess` passes a request for `/.env.local.php` to
  `index.php`, which answers `404`. With the document root set to the release
  root by mistake, the `.htaccess` of the release root answers `403` for
  everything. Keep the mode at `600` (see section 5).
- The document root is `public/`. Nothing else in the release is reachable
  over HTTP.
- `WOCHENEINKAUF_SETUP_TOKEN` stays empty except for the migration. Choose a
  random value of at least 32 characters each time you need it
  (`ddev exec php -r 'echo bin2hex(random_bytes(16));'`), and clear it right
  after the migration. Wrong tokens are rate limited (section 6).
- Use HTTPS only. The list codes in the URLs grant access to the lists. When
  `DEFAULT_URI` is an `https://` address, the release redirects every plain
  HTTP request to HTTPS.
- Upload over SFTP or FTPS only (section 5): the upload carries
  `.env.local.php`, and a modified `index.php` or `vendor/` file runs on the
  server with your rights.
- The unpack script (section 4) holds no secret: only the SHA-256 of the
  deployment token and the checksum of the archive. Its name is random, and
  it deletes itself after the request, so nobody can call it a second time.
  Choose a random `WOCHENEINKAUF_DEPLOY_TOKEN` of at least 32 characters.
- Back up the database with the hoster's tool and `var/images` with the FTP
  client. A new release never contains data, so a backup stays valid across
  an update.
- The password for the web client (section 4) protects the web client only,
  not the API: anybody who knows the address can use the API within the rate
  limits, as the apps do. Choose a long password: `.htpasswd` holds a bcrypt
  hash, which a fast computer cracks quickly for a weak password.
