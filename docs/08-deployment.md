# Deployment over FTP

The server runs on shared hosting without SSH: an Apache with `.htaccess`,
PHP-FPM 8.4 and one MariaDB database. The document root is the uploaded
`public/` directory. Nothing on the server needs the console, a shell or cron.

A release is a directory built on your machine (`make release`, see
[tools/build-release.php](../tools/build-release.php)). It contains the
application, a production `vendor/` directory, the built web client and the
configuration compiled into `.env.local.php`. You upload the directory with an
SFTP or FTPS client (section 4) and run the database migrations through an HTTP
endpoint.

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
  `Options -MultiViews`) and grants access to the document root, because the
  release root above it denies every request (next bullet). nginx needs the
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
  (section 9): keep `WOCHENEINKAUF_EVENTS_TOTAL` at `pm.max_children - 4` or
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
  the requests arrive from a private address (section 9).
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
| `WOCHENEINKAUF_SETUP_TOKEN` | a random string of at least 32 characters that allows the migration endpoint, for example from `ddev exec php -r 'echo bin2hex(random_bytes(16));'` (32 hexadecimal characters). The build refuses a shorter one. It is cleared after the setup, see section 5. |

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
  inside `public/`. When every release gets its own directory on the server
  (section 4), point it to a directory outside the release directories, for
  example `/INSTALLATION_DIR/images`: the photos are then still found after
  the switch to the new release.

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
   `tools/build-release.php`.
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

The result is `var/release`. The script prints the file count and the size.
Options: `--env-file=<file>` and `--out=<dir>` (inside `var/`),
`--help` lists them.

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
3. The first setup of section 5 runs with curl: `GET /healthz` must answer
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

## 4. Upload

Upload over SFTP or FTPS, never over plain FTP: `.env.local.php` carries the
database password, `APP_SECRET` and the setup token, and a replaced `index.php`
or `vendor/` file gives an attacker control over the server. Use a client in
binary mode that shows hidden files, or `.env.local.php`, `.htaccess` and
`public/.htaccess` are easy to miss.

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
The previous release directory stays untouched for the rollback (section 7),
and a request that arrives during the upload still gets the previous release.

When the hoster does not let you change the document root, upload into the
directory of the running release instead. Requests that arrive during the
upload can fail until `vendor/` and `src/` are complete, because the running
application loads classes from both. Upload at a quiet time. The site is
consistent again when the last file is there.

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

Optional, scripted with [lftp](https://lftp.yar.ru/). It speaks FTPS
(`ftps://HOST`) and SFTP (`sftp://HOST`, with your SSH keys or a password
prompt). Create the target directory before the upload:

```sh
lftp -u USER,PASSWORD ftps://HOST -e "mirror -R --delete --exclude var/cache/ --exclude var/images/ --exclude var/log/ var/release /INSTALLATION_DIR/releases/2026-12-07; quit"
```

The command has no `--only-newer`: with it, lftp transfers only files that are
newer than their copy on the server, so a file that the release reverted to an
older version would keep its wrong copy on the server. The excludes keep a
server's photos, cache and logs out of the mirror, so `--delete` does not
remove them when the target is the directory of a running release.

## 5. First setup

1. Create the database in the hoster's panel: MariaDB (or MySQL), character
   set `utf8mb4`. Note the host, the name, the user, the password and the
   server version. They belong in `DATABASE_URL` before the release is built.
2. Open `https://YOUR_DOMAIN/healthz`. The answer `503 {"detail": "schema_outdated"}`
   means the application runs and reaches the database, and only the tables
   are missing. A `500` here points to `DATABASE_URL` (wrong credentials,
   wrong database name) or to a missing PHP extension; the reason is in the
   log file, see section 8. A `404` means the document root does not point at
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
   | 500 | `{"detail": "migration failed"}` | a migration failed. The reason is in the log file (section 8), usually a missing privilege of the database user. |

   The endpoint needs only the token in the JSON body. It runs the migrations
   inside the request, so the server needs neither a console nor cron
   (`src/Setup/MigrationService.php:15-18`). A wrong token counts in the
   `not_found` rate limit (`WOCHENEINKAUF_RATE_NOT_FOUND_PER_MINUTE`, 30 per
   client address and minute), so guessing the token gets `429`; a right token
   is not counted (`src/Controller/SetupController.php`). Every rejected request
   is logged as a warning, without the token and the address (section 8). The
   build refuses a non-empty token shorter than 32 characters. The answers of
   the endpoint carry `Cache-Control: no-store` (`src/Http/NoStoreListener.php`).

4. Open `https://YOUR_DOMAIN/healthz` again: `200 {"ok": true}`.
5. Open `https://YOUR_DOMAIN/` in a browser. The first request builds the
   compiled container in `var/cache/prod` and takes a few seconds. Then the
   web shell appears and you can create a list.
6. Clear the setup token, right after the migration and before the site goes
   live: the token stays valid until it is removed from `.env.local.php`. With
   an empty `WOCHENEINKAUF_SETUP_TOKEN` the endpoint answers `404` and no
   can be triggered. Either set `WOCHENEINKAUF_SETUP_TOKEN=` in
   `deploy/.env.production.local`, run `make release` and upload only
   `.env.local.php`, or change the line in `.env.local.php` on the server to
   `'WOCHENEINKAUF_SETUP_TOKEN' => '',`. A change of `.env.local.php` takes
   effect with the next request; the cache does not have to be deleted for
   it. `DATABASE_URL` and `TRUSTED_PROXIES` are read at runtime as well. Only
   `WOCHENEINKAUF_API_PREFIX` is compiled into the cache: a changed prefix
   needs `var/cache/prod` deleted, the next request builds it again.

## 6. Updates

1. The release directory on the server stays as it is for the rollback
   (section 7). Rename `var/release` to `var/release-YYYY-MM-DD` before the
   next build to keep the built directory on your machine too.
2. `make release` (and `make build` first when the web client changed).
3. Upload into a fresh release directory and point the document root at its
   `public/` directory, as in section 4.
4. Nothing to delete: the new release directory has no `var/cache/prod` yet,
   the first request builds it. When you uploaded into the directory of the
   running release instead, delete `var/cache/prod` first: the compiled
   container refers to the files of the previous release.
5. Run `setup/migrate` again when the release notes announce a migration.
   Until then, the API answers `503 schema_outdated` and the web shell shows
   no data. Set the setup token for this step and clear it afterwards.
6. Check `healthz`.

## 7. Rollback

Point the document root back at the `public/` directory of the previous
release and check `healthz`. Nothing has to be uploaded: the previous release
still has its compiled container in `var/cache/prod`. The `.env.local.php` of
the previous release holds the setup token it was built with, when it was
built with one: blank the token there first (section 5, step 6), otherwise the
rollback switches the setup endpoint on again. When the document root cannot
be changed, upload the kept
`var/release-YYYY-MM-DD` directory as in section 4 instead, delete
`var/cache/prod` and check `healthz`.

A rollback restores the code, not the database schema: the migrations only run
forward. Roll back only to a release that needs no older schema, that is, a
release from before the first migration you ran after it.

## 8. Logs
## 8. Logs

Production logs go to files in `var/log` of the release
(`config/packages/monolog.yaml`, handler `nested`): one file per day,
`prod-YYYY-MM-DD.log`, kept for 14 days, with mode `600`. The lines are JSON.
An entry of level `warning` or higher is written together with the last 50
records of the same request. Responses `404` and `405` are not logged.
Deprecations go to a second file, `prod-deprecation-YYYY-MM-DD.log`.

The application creates `var/log` with the first entry, so `var/` must be
writable by PHP (section 1). Read the files over SFTP or FTPS (section 4); a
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

## 9. Cleanup, long polling and rate limits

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
  application writes a warning to the log file (section 8), once per PHP
  process, while `TRUSTED_PROXIES` is empty and the requests come from a
  private address,
  which is what a hoster proxy looks like (section 1). Measured in the staging
  project, which sits behind the ddev router
  with an empty `TRUSTED_PROXIES`: all visitors shared one address, and the
  eleventh list creation of an hour got `429`, whoever sent it.

## 10. Security notes

- All secrets are in `.env.local.php`, outside the document root, with mode
  `600`. The web server cannot deliver it: with the document root set
  correctly, `public/.htaccess` passes a request for `/.env.local.php` to
  `index.php`, which answers `404`. With the document root set to the release
  root by mistake, the `.htaccess` of the release root answers `403` for
  everything. Keep the mode at `600` (see section 4).
- The document root is `public/`. Nothing else in the release is reachable
  over HTTP.
- `WOCHENEINKAUF_SETUP_TOKEN` stays empty except for the migration. Choose a
  random value of at least 32 characters each time you need it
  (`ddev exec php -r 'echo bin2hex(random_bytes(16));'`), and clear it right
  after the migration. Wrong tokens are rate limited (section 5).
- Use HTTPS only. The list codes in the URLs grant access to the lists. When
  `DEFAULT_URI` is an `https://` address, the release redirects every plain
  HTTP request to HTTPS.
- Upload over SFTP or FTPS only (section 4): the upload carries
  `.env.local.php`, and a modified `index.php` or `vendor/` file runs on the
  server with your rights.
- Back up the database with the hoster's tool and `var/images` with the FTP
  client. A new release never contains data, so a backup stays valid across
  an update.
