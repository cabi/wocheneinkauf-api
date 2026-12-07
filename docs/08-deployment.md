# Deployment over FTP

The server runs on shared hosting without SSH: an Apache with `.htaccess`,
PHP-FPM 8.4 and one MariaDB database. The document root is the uploaded
`public/` directory. Nothing on the server needs the console, a shell or cron.

A release is a directory built on your machine (`make release`, see
[tools/build-release.php](../tools/build-release.php)). It contains the
application, a production `vendor/` directory, the built web client and the
configuration compiled into `.env.local.php`. You upload the directory with an
FTP client and run the database migrations through an HTTP endpoint.

## 1. What the hoster must provide

- PHP 8.4 with the extensions `pdo_mysql`, `mbstring`, `xml`, `ctype`, `iconv`
  and `fileinfo`. `intl`, `gd` and `exif` are not needed.
  `composer check-platform-reqs --no-dev` in the release directory lists the
  requirements of the packages.
- Apache 2.4 with `AllowOverride All` for the document root, so that
  `public/.htaccess` can switch on `mod_rewrite`. nginx needs the same rules
  in the server block; this document does not cover it.
- The document root points at the uploaded `public/` directory, not at the
  release root. Everything else in the release must lie outside the document
  root.
  Keep `public/` free of other directories, above all of directories named
  like API paths (`lists`, `items`, `bundles`, ...): Apache configurations
  that redirect requests for existing directories (the ddev default does it)
  answer such a request before `index.php` runs.
- MariaDB 10.x or MySQL 8 with one empty database in `utf8mb4`. The database
  user needs the rights to create and alter tables, because the migrations
  create the schema.
- `max_execution_time` of at least `WOCHENEINKAUF_LONG_POLL_SECONDS + 5`
  seconds (30 with the default of 25), and the FPM `request_terminate_timeout`
  and the Apache `TimeOut` at least as high. The long poll of the web shell
  (`GET /events` for an open list) keeps a request open for up to
  `WOCHENEINKAUF_LONG_POLL_SECONDS`.
- Enough PHP-FPM workers (`pm.max_children`) for the open tabs: every open long
  poll (`GET /events`) holds one worker for up to
  `WOCHENEINKAUF_LONG_POLL_SECONDS`. `pm.max_children` must be at least the
  number of clients that poll at the same time, plus headroom for the other
  requests. Measured in the staging project of section 3 with
  `pm.max_children = 8`: with 7 long polls open, `healthz` and a write each
  answered in 0.03 s; with 8 open, both waited 24 s, until the long polls
  ended.
- `post_max_size` of at least 5 MB plus some margin (the PHP default, 8M, is
  enough). Photos are sent as raw JPEG bodies of at most 5 MB
  (`App\Config\Settings::MAX_IMAGE_BYTES`) with their own size check, not as
  form uploads, so `upload_max_filesize` does not matter. A smaller
  `post_max_size` makes PHP drop every larger body before the application
  reads it. The photo routes see the declared `Content-Length` and answer
  `413` `{"detail": "image too large"}` (`src/Http/PhpBodyLimit.php`). PHP
  logs a warning ("POST Content-Length of ... bytes exceeds the limit of
  ...") for every such photo before the application runs. Keep
  `display_errors` off (the ddev images have it on): with it on, PHP prints
  that warning before the application's status line, and the answer becomes
  a `200` with the warning in front of the JSON body (measured in the
  staging project).
- A writable `var/` directory in the release: `var/cache` for the compiled
  container, `var/images` for the uploaded photos, `var/log` for logs.
- The installation directory is reachable over HTTPS.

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
| `APP_SECRET` | a random string, for example from `ddev exec php -r 'echo bin2hex(random_bytes(32));'` |
| `DATABASE_URL` | `mysql://USER:PASSWORD@HOST:3306/DATABASE?serverVersion=VERSION&charset=utf8mb4`. `VERSION` is the MariaDB or MySQL version the hoster shows, for example `10.11.19-MariaDB`. URL-encode special characters in the password (`@` becomes `%40`, `:` becomes `%3A`, `#` becomes `%23`, `/` becomes `%2F`). |
| `TRUSTED_PROXIES` | empty when Apache reaches the client directly. When the hoster puts a proxy or CDN in front, list its IP addresses or ranges (comma separated). The rate limits count per client address and take the address from `X-Forwarded-For` only for the proxies listed here. |
| `DEFAULT_URI` | the public address, for example `https://www.example.org` |
| `WOCHENEINKAUF_API_PREFIX` | the path the whole application is mounted under. `/` when the release has its own domain. |
| `WOCHENEINKAUF_PRIVACY` | `on` together with `WOCHENEINKAUF_OPERATOR` (your name and address) and `WOCHENEINKAUF_CONTACT` (an e-mail address), or `off` when the privacy notice comes from `WOCHENEINKAUF_PRIVACY_FILE`. |
| `WOCHENEINKAUF_SETUP_TOKEN` | a random string that allows the migration endpoint, for example from `ddev exec php -r 'echo bin2hex(random_bytes(16));'`. It is cleared after the setup, see section 5. |

The other variables in the template carry the application defaults. Remove the
`#` in front of a variable to change it.

Two settings matter on small hosting packages:

- `WOCHENEINKAUF_LONG_POLL_SECONDS` (default 25): every open web shell holds a
  PHP worker for this long. With few workers (small packages often allow only
  a handful), a few open tabs block the site for everybody. A value of 10 or
  lower helps; lower `max_execution_time` accordingly.
- `WOCHENEINKAUF_IMAGES` (default `%kernel.project_dir%/var/images`): the
  directory must lie outside the document root. The build refuses a path
  inside `public/`.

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
5. copies the application files and writes `.env.local.php` with every
   variable of the configuration file, and a `RELEASE` file with the build
   date and the git commit.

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
`public/.htaccess`. `make release-stage` can be repeated at any time.
`make release-unstage` stops the project and removes its containers.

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

Use an FTP client in binary mode. Create the installation directory when the
hoster did not do it (often `httpdocs/`, `public_html/` or `www/`), and upload
the **contents** of `var/release` into it, in this order:

1. `vendor/`
2. `src/`
3. `config/`
4. `app/web/`
5. `bin/`
6. the files in the root: `composer.json`, `composer.lock`, `LICENSE`,
   `RELEASE`, `.env.local.php`
7. `public/` last

Requests that arrive during the upload can fail until `vendor/` and `src/`
are complete, because the running application loads classes from both. Upload
at a quiet time. The site is consistent again when the last file is there.

`var/cache`, `var/log` and `var/images` are empty in the release. Most FTP
clients do not upload empty directories: create the three directories on the
server by hand and make them writable for PHP. Files can be `644` and
directories `755`. When the hoster runs PHP as your FTP user (the usual FPM
pool per account), set `.env.local.php` to `600`.

Show hidden files in the FTP client, or `.env.local.php` and
`public/.htaccess` are easy to miss.

Optional, scripted with [lftp](https://lftp.yar.ru/). Create the target
directory before the first upload:

```sh
lftp -u USER,PASSWORD HOST -e "set ftp:passive-mode true; mirror -R --delete --only-newer --exclude var/cache/ --exclude var/images/ --exclude var/log/ var/release /INSTALLATION_DIR; quit"
```

The excludes keep the server's photos and cache out of the mirror, so
`--delete` does not remove them.

## 5. First setup

1. Create the database in the hoster's panel: MariaDB (or MySQL), character
   set `utf8mb4`. Note the host, the name, the user, the password and the
   server version. They belong in `DATABASE_URL` before the release is built.
2. Open `https://YOUR_DOMAIN/healthz`. The answer `503 {"detail": "schema_outdated"}`
   means the application runs and reaches the database, and only the tables
   are missing. A `500` here points to `DATABASE_URL` (wrong credentials,
   wrong database name) or to a missing PHP extension; the reason is in the
   error log, see section 8. A `404` means the document root does not point at
   `public/` or `WOCHENEINKAUF_API_PREFIX` is wrong.
3. Run the migrations once, with any HTTP client:

   ```sh
   curl -X POST -H 'Content-Type: application/json' \
     -d '{"token": "YOUR_SETUP_TOKEN"}' \
     https://YOUR_DOMAIN/setup/migrate
   ```

   The path starts with `WOCHENEINKAUF_API_PREFIX`. The endpoint answers:

   | Status | Body | Meaning |
   | --- | --- | --- |
   | 200 | `{"ok": true, "migrations": N}` | N migrations ran. The schema is current. |
   | 401 | `{"detail": "unauthorized"}` | the token does not match `WOCHENEINKAUF_SETUP_TOKEN`. |
   | 404 | `{"detail": "Not Found"}` | `WOCHENEINKAUF_SETUP_TOKEN` is empty, or the path is wrong. |
   | 500 | `{"detail": "migration failed"}` | a migration failed. The reason is in the error log, usually a missing privilege of the database user. |

   The endpoint needs only the token in the JSON body. It runs the migrations
   inside the request, so the server needs neither a console nor cron
   (`src/Setup/MigrationService.php:15-18`), and it is not rate limited: its
   only guards are the token and the switch-off through an empty token
   (`src/Controller/SetupController.php:19-27,41-47`). Its answers carry
   `Cache-Control: no-store` (`src/Http/NoStoreListener.php:22-26`).

4. Open `https://YOUR_DOMAIN/healthz` again: `200 {"ok": true}`.
5. Open `https://YOUR_DOMAIN/` in a browser. The first request builds the
   compiled container in `var/cache/prod` and takes a few seconds. Then the
   web shell appears and you can create a list.
6. Clear the setup token. With an empty `WOCHENEINKAUF_SETUP_TOKEN` the
   endpoint answers `404` and no migration can be triggered. Either set
   `WOCHENEINKAUF_SETUP_TOKEN=` in `deploy/.env.production.local`, run
   `make release` and upload only `.env.local.php`, or change the line in
   `.env.local.php` on the server to `'WOCHENEINKAUF_SETUP_TOKEN' => '',`.
   A change of `.env.local.php` takes effect with the next request; the
   cache does not have to be deleted for it.

## 6. Updates

1. Keep the current release for the rollback: rename `var/release` to
   `var/release-YYYY-MM-DD` before the next build.
2. `make release` (and `make build` first when the web client changed).
3. Upload as described in section 4. The upload order is the same.
4. Delete `var/cache/prod` on the server with the FTP client. The compiled
   container refers to the files of the previous release.
5. Run `setup/migrate` again when the release notes announce a migration.
   Until then, the API answers `503 schema_outdated` and the web shell shows
   no data. Set the setup token for this step and clear it afterwards.
6. Check `healthz`.

## 7. Rollback

Upload the kept `var/release-YYYY-MM-DD` directory in the same order, delete
`var/cache/prod` and check `healthz`. A rollback restores the code, not the
database schema: the migrations only run forward. Roll back only to a release
that needs no older schema, that is, a release from before the first migration
you ran after it.

## 8. Logs

Production logs go to the error output of the PHP process
(`config/packages/monolog.yaml`, handler `php://stderr`). The hoster's panel
shows this output as the error log of the domain, often a file `error_log` in
the installation directory or under `logs/`. `var/log` exists but stays empty.

The lines are JSON. An entry of level `error` or higher is written together
with the last 50 records of the same request. Responses `404` and `405` are
not logged.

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
  `pm.max_children` (see section 1).
- The rate limits (`WOCHENEINKAUF_RATE_*`) apply per client address. A request
  above the limit gets `429` with a `Retry-After` header. The address is
  read from `X-Forwarded-For` only for the proxies in `TRUSTED_PROXIES`. An
  empty `TRUSTED_PROXIES` behind a hoster proxy makes all visitors share one
  address, so the limits apply to all of them together. A `TRUSTED_PROXIES`
  that lists proxies nobody controls lets clients forge their address.

## 10. Security notes

- All secrets are in `.env.local.php`, outside the document root. The web
  server cannot deliver it: `public/.htaccess` passes requests for files that
  do not exist to `index.php`; a request for `/.env.local.php` gets `403` or
  `404`, never the file.
- The document root is `public/`. Nothing else in the release is reachable
  over HTTP.
- `WOCHENEINKAUF_SETUP_TOKEN` stays empty except for the migration. Choose a
  random value each time you need it.
- Use HTTPS only. The list codes in the URLs grant access to the lists.
- Back up the database with the hoster's tool and `var/images` with the FTP
  client. A new release never contains data, so a backup stays valid across
  an update.
