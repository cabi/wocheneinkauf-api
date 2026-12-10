#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Config\ConfigurationException;
use App\Config\SettingsFactory;
use App\Privacy\PrivacyNotice;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;

/*
 * Build a release directory for the FTP deployment (see docs/08-deployment.md).
 *
 * Usage, inside the ddev web container or through "make release":
 *   php tools/build-release.php [--env-file=<file>] [--out=<dir>] [--build-web]
 *   php tools/build-release.php --env-only [--env-file=<file>] [--out=<dir>]
 *
 * Defaults: --env-file=deploy/.env.production.local --out=var/release
 *
 * Exit codes:
 *   0  release built, or the env file of an existing release written
 *   1  build refused (missing input, invalid configuration) or failed
 *
 * The release is the application with a production vendor/ directory and
 * .env.local.php compiled from the given env file. Nothing else is needed on
 * the server, and no .env file is part of it.
 *
 * --env-only writes .env.local.php into an existing release directory, after
 * the same checks, and copies nothing. With a password for the web client
 * configured (WOCHENEINKAUF_HTPASSWD_FILE in the env file, its content in the
 * environment variable WOCHENEINKAUF_HTPASSWD), both modes write the password
 * file and its rules into the release as well
 * (WebPassword::install()). The deployment pipeline
 * (docs/08-deployment.md, section "Deployment with GitHub Actions") keeps the
 * env file out of the release it passes around, because the file holds secrets.
 */

final class BuildRelease
{
    private const USAGE = <<<'TXT'
        Build a release directory for the FTP deployment.

        Usage:
          php tools/build-release.php [options]          (inside ddev, or: make release)
          php tools/build-release.php --env-only [options]

        Options:
          --env-file=<file>  env file with the production configuration
                             (default: deploy/.env.production.local; template:
                             deploy/.env.production.local.example)
          --out=<dir>        release directory, inside var/ (default: var/release);
                             with --env-only the directory of an existing release
          --build-web        run the web client build (npm run build in web/) first
          --env-only         write .env.local.php into the release directory, after
                             the checks of the full build, and the password file
                             of the web client when one is configured
          -h, --help         show this help

        TXT;

    private const DEFAULT_ENV_FILE = 'deploy/.env.production.local';
    private const DEFAULT_OUT = 'var/release';

    private const ENV_FILE_HINT = 'Configuration file. Copy deploy/.env.production.local.example to deploy/.env.production.local and fill it in.';

    /**
     * @param list<string> $args command line arguments without the script name
     */
    public static function main(array $args, string $root): int
    {
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            fwrite(STDERR, 'build-release: PHP 8.4 or newer is required, found '.PHP_VERSION.".\n");

            return 1;
        }
        if (\in_array('--help', $args, true) || \in_array('-h', $args, true)) {
            fwrite(STDOUT, self::USAGE);

            return 0;
        }

        try {
            $projectDir = realpath($root);
            if ($projectDir === false) {
                throw new BuildException("Cannot resolve the project directory $root.");
            }
            // Symfony Dotenv is needed to read the env file. It comes from the
            // development vendor/ directory; the application classes are loaded
            // from the release itself, see assemble().
            if (!is_file($projectDir.'/vendor/autoload.php')) {
                throw new BuildException('vendor/autoload.php is missing. Run "ddev composer install" first.');
            }
            require $projectDir.'/vendor/autoload.php';
            $options = self::parseOptions($args);
            $envFile = self::absolutePath($projectDir, $options->envFile);
            $out = self::releaseDir($projectDir, $options->out);
            if ($options->envOnly) {
                self::writeEnvFile($projectDir, $envFile, $out);

                return 0;
            }
            self::prepare($projectDir, $envFile, $options->buildWeb);
            try {
                self::assemble($projectDir, $envFile, $out);
            } catch (\Throwable $e) {
                FileTools::removeTree($out.'-staging');

                throw $e;
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'build-release: '.self::describe($e)."\n");

            return 1;
        }

        return 0;
    }

    /**
     * @param list<string> $args
     */
    private static function parseOptions(array $args): BuildOptions
    {
        $values = ['--env-file' => self::DEFAULT_ENV_FILE, '--out' => self::DEFAULT_OUT];
        $flags = ['--build-web' => false, '--env-only' => false];
        for ($i = 0, $count = \count($args); $i < $count; ++$i) {
            $arg = $args[$i];
            if (isset($flags[$arg])) {
                $flags[$arg] = true;
                continue;
            }
            $equals = strpos($arg, '=');
            $name = $equals === false ? $arg : substr($arg, 0, $equals);
            if (!isset($values[$name])) {
                throw new BuildException("Unknown option \"$arg\". Run with --help for the usage.");
            }
            $value = $equals === false ? ($args[$i + 1] ?? null) : substr($arg, $equals + 1);
            if ($value === null || $value === '') {
                throw new BuildException("Option \"$name\" needs a value.");
            }
            if ($equals === false) {
                ++$i;
            }
            $values[$name] = $value;
        }
        self::checkFlags($flags);

        return new BuildOptions($values['--env-file'], $values['--out'], $flags['--build-web'], $flags['--env-only']);
    }

    /**
     * @param array<string, bool> $flags
     */
    private static function checkFlags(array $flags): void
    {
        if ($flags['--build-web'] && $flags['--env-only']) {
            throw new BuildException('Option --build-web has no effect together with --env-only, which writes the env file only. Drop one of the two.');
        }
    }

    /** A path as given on the command line: absolute, or relative to the project directory. */
    private static function absolutePath(string $projectDir, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $projectDir.'/'.$path;
    }

    /**
     * The release directory. It must sit inside var/, so that replacing it can
     * never touch a source tree.
     */
    private static function releaseDir(string $projectDir, string $out): string
    {
        $out = rtrim(self::absolutePath($projectDir, $out), '/');
        $varDir = $projectDir.'/var';
        FileTools::mkdir($varDir);
        $parent = realpath(dirname($out));
        if ($parent === false || !str_starts_with($parent.'/', $varDir.'/')) {
            throw new BuildException("The release directory must be inside var/, got \"$out\".");
        }

        return $out;
    }

    /** Checks everything that must be in place before the release is assembled. */
    private static function prepare(string $projectDir, string $envFile, bool $buildWeb): void
    {
        self::assertReadableFile($envFile, self::ENV_FILE_HINT);
        self::assertReadableFile($projectDir.'/composer.json', 'composer.json');
        self::assertReadableFile($projectDir.'/composer.lock', 'composer.lock');
        FileTools::assertExecutable('composer', 'Composer is part of the ddev web container: run "make release" or "ddev exec php tools/build-release.php".');
        WebClient::ensureBuilt($projectDir, $buildWeb);
    }

    private static function assertReadableFile(string $path, string $what): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new BuildException("Cannot read $path. $what");
        }
    }


    private static function assemble(string $projectDir, string $envFile, string $out): void
    {
        $staging = $out.'-staging';
        FileTools::removeTree($staging);
        $env = EnvFile::read($envFile, $projectDir);
        ReleaseTree::installDependencies($projectDir, $staging);
        self::compileEnvFile($env, $staging);
        ReleaseTree::copyApplication($projectDir, $staging);
        ReleaseTree::appendHttpsRedirect($staging.'/public', $env->variables['DEFAULT_URI'] ?? '');
        WebPassword::install($staging, $env, WebPassword::content());
        $release = ReleaseTree::writeReleaseFile($staging.'/RELEASE', $projectDir, $env->path, $staging);
        foreach (['var/cache', 'var/log', 'var/images'] as $dir) {
            FileTools::mkdir($staging.'/'.$dir);
        }
        ReleaseTree::denyDirectAccess($staging);

        $scan = ReleaseTree::scan($staging);
        if ($scan['forbidden'] !== []) {
            throw new BuildException("Unexpected files in the release:\n  ".implode("\n  ", $scan['forbidden']));
        }
        FileTools::removeTree($out);
        if (!rename($staging, $out)) {
            throw new BuildException("Cannot move $staging to $out.");
        }

        $text = sprintf(
            "Release built: %s\n  %s files, %.1f MB\n  %s\n  Next: upload the contents to the server, see docs/08-deployment.md.\n",
            FileTools::displayPath($projectDir, $out),
            number_format($scan['files']),
            $scan['bytes'] / 1024 / 1024,
            str_replace("\n", "\n  ", trim($release)),
        );
        fwrite(STDOUT, $text);
    }

    /** The --env-only mode: the env file of an existing release directory, plus the password for the web client when one is configured. */
    private static function writeEnvFile(string $projectDir, string $envFile, string $releaseDir): void
    {
        self::assertReadableFile($envFile, self::ENV_FILE_HINT);
        if (!is_file($releaseDir.'/vendor/autoload.php')) {
            throw new BuildException('vendor/autoload.php is missing in '.FileTools::displayPath($projectDir, $releaseDir).'. --env-only needs an existing release directory with its vendor/ directory.');
        }
        $env = EnvFile::read($envFile, $projectDir);
        self::compileEnvFile($env, $releaseDir);
        $passwordFile = WebPassword::install($releaseDir, $env, WebPassword::content());
        $text = sprintf("Env file written: %s\n", FileTools::displayPath($projectDir, $releaseDir.'/.env.local.php'));
        if (null !== $passwordFile) {
            $text .= sprintf("Password file written: %s, with its rules in public/.htaccess\n", FileTools::displayPath($projectDir, $passwordFile));
        }
        fwrite(STDOUT, $text.sprintf("  Next: upload %s into the release directory on the server, see docs/08-deployment.md.\n", null === $passwordFile ? 'it' : 'them'));
    }

    /**
     * Checks the configuration with the classes of the release, which its
     * autoloader provides, and writes .env.local.php. Composer prepends the
     * autoloader it registers, so the application classes then come from the
     * release, not from the development copy.
     */
    private static function compileEnvFile(EnvFile $env, string $releaseDir): void
    {
        require $releaseDir.'/vendor/autoload.php';
        $env->validate($releaseDir);
        FileTools::writeFile($releaseDir.'/.env.local.php', $env->toPhp(), 0600);
    }

    private static function describe(\Throwable $e): string
    {
        return $e instanceof BuildException ? $e->getMessage() : $e::class.': '.$e->getMessage();
    }
}

/** The production configuration: the env file that becomes .env.local.php on the server. */
final readonly class EnvFile
{
    /**
     * Variables the compiled container reads on every request. They may be empty.
     * Every other variable is optional, WOCHENEINKAUF_HTPASSWD_FILE included:
     * absent or empty means that the web client asks for no password.
     */
    private const REQUIRED_KEYS = ['TRUSTED_PROXIES', 'WOCHENEINKAUF_API_PREFIX', 'WOCHENEINKAUF_SETUP_TOKEN'];

    /**
     * @param array<string, string> $variables
     */
    public function __construct(
        public string $path,
        public array $variables,
    ) {
    }

    /** Parses KEY=VALUE lines with the rules of Symfony Dotenv, the same rules that apply to a .env file. */
    public static function read(string $path, string $projectDir): self
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new BuildException("Cannot read $path.");
        }
        $shownPath = FileTools::displayPath($projectDir, $path);
        $variables = [];
        try {
            foreach ((new Dotenv())->parse($contents, $shownPath) as $name => $value) {
                if (!\is_string($name) || !\is_string($value)) {
                    throw new BuildException("Cannot parse $shownPath: a line does not have the form KEY=VALUE.");
                }
                $variables[$name] = $value;
            }
        } catch (FormatException $e) {
            // The first line of the message names the problem and the line. The
            // lines after it quote the file, and the file holds secrets.
            throw new BuildException('Syntax error in the env file: '.explode("\n", $e->getMessage(), 2)[0]);
        }

        return new self($shownPath, $variables);
    }

    /**
     * Applies the checks the kernel applies when it boots, so that a release
     * that cannot start is never built. Needs the autoloader of the release.
     */
    public function validate(string $projectDir): void
    {
        $problems = self::findProblems($this->variables);
        if ($problems !== []) {
            throw new BuildException("The configuration would make the application refuse to start:\n  - ".implode("\n  - ", $problems));
        }
        $env = self::expandProjectDir($this->variables, $projectDir);
        try {
            $settings = SettingsFactory::load($env);
            PrivacyNotice::load($settings);
        } catch (ConfigurationException $e) {
            throw new BuildException('The configuration would make the kernel throw ConfigurationException on boot: '.$e->getMessage());
        }
        self::assertImagesDirSurvivesDeployments($settings->imagesDir, $projectDir);
        if (trim($this->variables['WOCHENEINKAUF_SETUP_TOKEN'] ?? '') === '') {
            fwrite(STDOUT, "Note: WOCHENEINKAUF_SETUP_TOKEN is empty, so POST /setup/migrate is disabled in this release.\n");
        }
    }

    /** The content of .env.local.php: every variable of the env file as a PHP literal. */
    public function toPhp(): string
    {
        $lines = [
            '<?php',
            '',
            '// Generated by tools/build-release.php from '.basename($this->path).'. Change that file and build again.',
            '',
            'return [',
        ];
        foreach ($this->variables as $name => $value) {
            $lines[] = '    '.var_export($name, true).' => '.var_export($value, true).',';
        }
        $lines[] = '];';

        return implode("\n", $lines)."\n";
    }

    /**
     * Problems the build can name before the application classes are loaded.
     *
     * @param array<string, string> $env
     * @return list<string>
     */
    private static function findProblems(array $env): array
    {
        $problems = [];
        if (($env['APP_ENV'] ?? '') !== 'prod') {
            $problems[] = 'APP_ENV must be prod.';
        }
        if (($env['APP_DEBUG'] ?? '') !== '0') {
            $problems[] = 'APP_DEBUG must be 0.';
        }
        if (\strlen(trim($env['APP_SECRET'] ?? '')) < 32) {
            $problems[] = "APP_SECRET is empty or shorter than 32 characters. Generate it with: php -r 'echo bin2hex(random_bytes(16));'";
        }
        $database = self::checkDatabaseUrl($env['DATABASE_URL'] ?? '');
        if ($database !== null) {
            $problems[] = $database;
        }
        $defaultUri = self::checkHttpUrl($env['DEFAULT_URI'] ?? '', 'DEFAULT_URI');
        if ($defaultUri !== null) {
            $problems[] = $defaultUri;
        }
        $token = trim($env['WOCHENEINKAUF_SETUP_TOKEN'] ?? '');
        if ($token !== '' && \strlen($token) < 32) {
            $problems[] = "WOCHENEINKAUF_SETUP_TOKEN has fewer than 32 characters. Generate it with: php -r 'echo bin2hex(random_bytes(16));'";
        }

        return [...$problems, ...self::findMissingKeys($env), ...self::findPlaceholders($env)];
    }

    /**
     * @param array<string, string> $env
     * @return list<string>
     */
    private static function findMissingKeys(array $env): array
    {
        $missing = [];
        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $env)) {
                $missing[] = "$key is missing. Set it in the env file as the template shows it; an empty value is allowed.";
            }
        }

        return $missing;
    }

    /**
     * The example file marks values to replace with brackets, as in
     * [password]. A bracket in a value means that the file was not filled in.
     *
     * @param array<string, string> $env
     * @return list<string>
     */
    private static function findPlaceholders(array $env): array
    {
        $left = [];
        foreach ($env as $key => $value) {
            if (!\in_array($key, ['WOCHENEINKAUF_OPERATOR', 'WOCHENEINKAUF_CONTACT'], true) && preg_match('/\[[^\]]*\]/', $value) === 1) {
                $left[] = "$key still contains a placeholder in brackets: $value";
            }
        }

        return $left;
    }

    private static function checkDatabaseUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (!\in_array($parts['scheme'] ?? null, ['mysql', 'mariadb'], true)) {
            return 'DATABASE_URL must start with mysql:// or mariadb://.';
        }
        if (($parts['host'] ?? '') === '' || ($parts['user'] ?? '') === '' || ltrim($parts['path'] ?? '', '/') === '') {
            return 'DATABASE_URL needs a user, a host and a database name, e.g. mysql://user:password@localhost:3306/dbname.';
        }
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        if (!\is_string($query['serverVersion'] ?? null) || $query['serverVersion'] === '') {
            return 'DATABASE_URL needs the serverVersion parameter with the hoster\'s MariaDB or MySQL version, e.g. ?serverVersion=10.11.19-MariaDB&charset=utf8mb4.';
        }
        if (($query['charset'] ?? null) !== 'utf8mb4') {
            return 'DATABASE_URL needs the parameter charset=utf8mb4.';
        }

        return null;
    }

    private static function checkHttpUrl(string $url, string $name): ?string
    {
        $parts = parse_url($url);
        if (!\in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return "$name must be an http(s) URL, e.g. https://example.org.";
        }

        return null;
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private static function expandProjectDir(array $env, string $projectDir): array
    {
        return array_map(static fn (string $value): string => str_replace('%kernel.project_dir%', $projectDir, $value), $env);
    }

    /**
     * A deployment replaces these directories of the release root as a whole,
     * so uploaded photos must not live in any of them.
     */
    private const REPLACED_DIRECTORIES = ['app', 'bin', 'config', 'public', 'src', 'vendor'];

    private static function assertImagesDirSurvivesDeployments(string $imagesDir, string $projectDir): void
    {
        if (!str_starts_with($imagesDir, '/')) {
            throw new BuildException("WOCHENEINKAUF_IMAGES must be an absolute path or start with %kernel.project_dir%, got \"$imagesDir\".");
        }
        $imagesPath = FileTools::normalizePath($imagesDir);
        foreach (self::REPLACED_DIRECTORIES as $directory) {
            if (str_starts_with($imagesPath.'/', FileTools::normalizePath($projectDir.'/'.$directory).'/')) {
                $downloadable = 'public' === $directory ? ' Apache serves public/, so uploaded photos there would be downloadable as well.' : '';

                throw new BuildException("WOCHENEINKAUF_IMAGES points into $directory/, which a deployment replaces; use a directory under var/.$downloadable");
            }
        }
    }
}

/** The files of the release directory: vendor/, the application files and the final scan. */
final class ReleaseTree
{
    private const COMPOSER_INSTALL = [
        'composer', 'install', '--no-dev', '--prefer-dist', '--optimize-autoloader',
        '--classmap-authoritative', '--no-scripts', '--no-interaction', '--no-progress',
    ];

    private const LOADER_SUFFIX = 'WocheneinkaufRelease';

    private const HTTPS_REDIRECT_MARKER = '# Added by tools/build-release.php because DEFAULT_URI is https: redirect plain HTTP.';

    private const HTTPS_REDIRECT = self::HTTPS_REDIRECT_MARKER."\n"
        ."# Behind a TLS-terminating proxy the proxy must send X-Forwarded-Proto, otherwise this loops.\n"
        ."RewriteCond %{HTTPS} !on\n"
        ."RewriteCond %{HTTP:X-Forwarded-Proto} !https\n"
        .'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L,NE]';

    private const DENY_ALL = "# Written by tools/build-release.php: the document root must not be this directory.\n"
        ."# When it is, Apache answers 403 instead of delivering a file.\n"
        ."Require all denied\n"
        ."Options -Indexes\n";

    /**
     * Installs the production vendor/ directory in a temporary copy of
     * composer.json, composer.lock and src/, so the development vendor/ stays
     * untouched. The copy becomes the release root.
     */
    public static function installDependencies(string $projectDir, string $staging): void
    {
        $composerDir = $staging.'/composer';
        FileTools::mkdir($composerDir);
        FileTools::writeFile($composerDir.'/composer.json', self::releaseComposerJson($projectDir.'/composer.json'));
        FileTools::copyFile($projectDir.'/composer.lock', $composerDir.'/composer.lock');
        FileTools::copyTree($projectDir.'/src', $composerDir.'/src');

        fwrite(STDOUT, "Installing production dependencies...\n");
        FileTools::run(self::COMPOSER_INSTALL, $composerDir);

        foreach (['vendor', 'src', 'composer.json', 'composer.lock'] as $entry) {
            if (!rename($composerDir.'/'.$entry, $staging.'/'.$entry)) {
                throw new BuildException("Cannot move $entry into the release.");
            }
        }
        FileTools::removeTree($composerDir);
    }

    /**
     * composer.json of the release with a fixed "config.autoloader-suffix".
     * Without a suffix, Composer names the classes of an autoloader after the
     * content hash of composer.lock, so a vendor/ directory installed from the
     * same composer.lock has the same class names as the autoloader of the
     * release. assemble() loads both autoloaders in one process, which then
     * fails with "Cannot redeclare class ComposerAutoloaderInit...".
     */
    public static function releaseComposerJson(string $composerJson): string
    {
        $contents = file_get_contents($composerJson);
        if ($contents === false) {
            throw new BuildException("Cannot read $composerJson.");
        }
        try {
            $json = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new BuildException("$composerJson is not valid JSON: {$e->getMessage()}", 0, $e);
        }
        if (!is_array($json)) {
            throw new BuildException("$composerJson must be a JSON object.");
        }
        $config = $json['config'] ?? [];
        if (!is_array($config)) {
            throw new BuildException("The \"config\" key of $composerJson must be a JSON object too.");
        }
        $config['autoloader-suffix'] = self::LOADER_SUFFIX;
        $json['config'] = $config;

        return json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    public static function copyApplication(string $projectDir, string $staging): void
    {
        FileTools::copyFile($projectDir.'/LICENSE', $staging.'/LICENSE');
        FileTools::copyFile($projectDir.'/bin/console', $staging.'/bin/console');
        FileTools::copyTree($projectDir.'/public', $staging.'/public', ['bundles']);
        // reference.php and schema.json describe the config options for humans and editors.
        FileTools::copyTree($projectDir.'/config', $staging.'/config', ['reference.php', 'schema.json']);
        FileTools::copyTree($projectDir.'/app/web', $staging.'/app/web');
        if (is_dir($projectDir.'/translations')) {
            FileTools::copyTree($projectDir.'/translations', $staging.'/translations');
        }
    }

    /** Writes the RELEASE file and returns its text. */
    public static function writeReleaseFile(string $file, string $projectDir, string $envFile, string $releaseDir): string
    {
        $status = FileTools::git('status --porcelain', $projectDir);
        $text = sprintf(
            "Wocheneinkauf server release\nbuilt: %s\ncommit: %s\ntree: %s\nenv: %s\nweb: %s\n",
            date('c'),
            FileTools::git('rev-parse --short HEAD', $projectDir) ?? 'unknown',
            $status === null ? 'unknown' : ($status === '' ? 'clean' : 'dirty (uncommitted changes)'),
            $envFile,
            self::webHash($releaseDir.'/app/web'),
        );
        FileTools::writeFile($file, $text);

        return $text;
    }

    /**
     * SHA-256 over the relative paths and the contents of all files under
     * app/web. app/web is not tracked by git, so an untracked or stale web
     * client build shows in the RELEASE file only through this value.
     */
    private static function webHash(string $webDir): string
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webDir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = [substr($file->getPathname(), strlen($webDir) + 1), $file->getPathname()];
            }
        }
        sort($files);

        $context = hash_init('sha256');
        foreach ($files as [$relative, $path]) {
            hash_update($context, $relative."\n");
            hash_update_file($context, $path);
        }

        return hash_final($context);
    }

    /**
     * Redirects every plain HTTP request to HTTPS when DEFAULT_URI is https.
     * Behind a TLS-terminating proxy Apache sees HTTP only, so a request with
     * X-Forwarded-Proto: https must pass, or the redirect would loop.
     */
    public static function appendHttpsRedirect(string $publicDir, string $defaultUri): void
    {
        if ('https' !== parse_url($defaultUri, PHP_URL_SCHEME)) {
            return;
        }

        $file = $publicDir.'/.htaccess';
        $htaccess = file_get_contents($file);
        if ($htaccess === false) {
            throw new BuildException("Cannot read $file.");
        }
        if (str_contains($htaccess, self::HTTPS_REDIRECT_MARKER)) {
            return;
        }
        $engine = '    RewriteEngine On';
        $position = strpos($htaccess, $engine);
        if ($position === false) {
            throw new BuildException("Cannot find 'RewriteEngine On' in $file, so the HTTPS redirect cannot be added.");
        }
        $block = "\n\n".preg_replace('/^/m', '    ', self::HTTPS_REDIRECT);
        $position += \strlen($engine);
        FileTools::writeFile($file, substr($htaccess, 0, $position).$block.substr($htaccess, $position));
    }

    /**
     * Fails closed when the document root points at the release root, at var/
     * or at var/images/ by mistake: Apache then answers 403 instead of
     * delivering a file. public/ grants access again with its own .htaccess. An
     * images directory outside the release lies outside the document root by
     * the build's check and needs no file. `Options -Indexes` turns the directory
     * listing off in the three directories as well.
     */
    public static function denyDirectAccess(string $releaseDir): void
    {
        foreach (['', '/var', '/var/images'] as $dir) {
            FileTools::writeFile($releaseDir.$dir.'/.htaccess', self::DENY_ALL);
        }
    }

    /**
     * Counts the files and looks for files that must not be shipped.
     *
     * @return array{files: int, bytes: int, forbidden: list<string>}
     */
    public static function scan(string $dir): array
    {
        $result = ['files' => 0, 'bytes' => 0, 'forbidden' => []];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($dir) + 1);
            ++$result['files'];
            $result['bytes'] += (int) $file->getSize();
            if (self::isForbidden($relative)) {
                $result['forbidden'][] = $relative;
            }
        }

        return $result;
    }

    private static function isForbidden(string $relative): bool
    {
        $segments = explode('/', $relative);
        $name = $segments[\count($segments) - 1];
        if (\in_array($segments[0], ['.ddev', '.git', '.pi', 'node_modules', 'tests'], true)) {
            return true;
        }
        if ($segments[0] === 'var' && ($segments[1] ?? null) === 'cache') {
            return true;
        }
        if (str_starts_with($name, '.env') && $name !== '.env.local.php') {
            return true;
        }
        // Packages in vendor/ ship their own .gitignore and .gitattributes files.
        if ($segments[0] !== 'vendor' && str_starts_with($name, '.git')) {
            return true;
        }

        return str_starts_with($name, 'phpstan') || str_starts_with($name, 'phpmd');
    }

}

/**
 * The password in front of the web client (docs/08-deployment.md, "Password
 * for the web client"): a password file in the release root and rules in
 * public/.htaccess that ask every request but the API for a password, because
 * the Android app and the CLI send none. Apache ORs a plain "Require all
 * granted" with a "Require valid-user" of the same context, so the rules
 * replace the grant.
 */
final class WebPassword
{
    private const MARKER = '# Added by tools/build-release.php because WOCHENEINKAUF_HTPASSWD_FILE is set:';

    /** The rules that replace "Require all granted" in public/.htaccess; <file> and <regex-prefix> are filled in. */
    private const RULES = '# Added by tools/build-release.php because WOCHENEINKAUF_HTPASSWD_FILE is set:'."\n"

        ."# the web client asks for a password, the API stays open for the apps (the\n"
        ."# Android app and the CLI send none). An unknown path asks for the password.\n"
        ."AuthType Basic\n"
        ."AuthName \"Wocheneinkauf\"\n"
        ."AuthUserFile \"<file>\"\n"
        ."\n"
        ."# Request paths of the API (docs/02-openapi.yaml) under the API prefix need\n"
        ."# no password; ? covers query strings. The rewrite hands the request to\n"
        ."# index.php as an internal redirect, which renames the variable to\n"
        ."# REDIRECT_WEK_API_REQUEST, so both names pass.\n"
        ."SetEnvIf Request_URI \"^<regex-prefix>/(healthz|info|words|privacy|lists|list|items|photos|images|events|bundles|bundle|setup)(/|\\?|$)\" WEK_API_REQUEST\n"
        ."# The one-time script of a deployment (tools/prepare-unpack.php) needs no\n"
        ."# password either: it carries a token of its own and deletes itself.\n"
        ."SetEnvIf Request_URI \"^<regex-prefix>/unpack-[0-9a-f]{32}\\.php$\" WEK_API_REQUEST\n"
        ."<RequireAny>\n"
        ."    Require env WEK_API_REQUEST REDIRECT_WEK_API_REQUEST\n"
        ."</RequireAny>\n"
        ."<RequireAny>\n"
        ."    Require valid-user\n"
        .'</RequireAny>';

    /** The content of the password file as the pipeline passes it: one or more lines USER:HASH, or nothing. */
    public static function content(): string
    {
        $content = getenv('WOCHENEINKAUF_HTPASSWD');

        return false === $content ? '' : $content;
    }

    /**
     * Writes .htpasswd into the release root and the rules into public/.htaccess
     * when the env file names the password file (WOCHENEINKAUF_HTPASSWD_FILE)
     * and $content holds its lines. Nothing is written before every check has
     * passed.
     *
     * Returns the password file of the release, or null when no password is configured.
     */
    public static function install(string $releaseDir, EnvFile $env, string $content): ?string
    {
        $file = trim($env->variables['WOCHENEINKAUF_HTPASSWD_FILE'] ?? '');
        $content = trim($content);

        if ('' === $file && '' === $content) {
            return null;
        }
        if ('' === $content) {
            throw new BuildException('WOCHENEINKAUF_HTPASSWD_FILE is set, but WOCHENEINKAUF_HTPASSWD is empty: the web client would ask for a password nobody has. Put the password file there (htpasswd -nbB USER PASSWORD).');
        }
        if ('' === $file) {
            throw new BuildException('WOCHENEINKAUF_HTPASSWD is set, but WOCHENEINKAUF_HTPASSWD_FILE is empty: the password file would not be used. Set the path of the file on the server, outside public/, or remove the password.');
        }

        $file = self::fileOnServer($file);
        if (!self::isPasswordFile($content)) {
            throw new BuildException('WOCHENEINKAUF_HTPASSWD is not a password file: expected lines like USER:HASH from htpasswd -nbB USER PASSWORD.');
        }

        $htaccessFile = $releaseDir.'/public/.htaccess';
        $htaccess = file_get_contents($htaccessFile);
        if (false === $htaccess) {
            throw new BuildException("Cannot read $htaccessFile.");
        }
        $htaccess = self::rules($htaccess, $file, $env->variables['WOCHENEINKAUF_API_PREFIX'] ?? '/', $htaccessFile);

        // 0644: Apache often runs as another user than the FTP account. The
        // hash is not downloadable: the file lies outside public/, and the
        // .htaccess of the release root denies every request.
        FileTools::writeFile($releaseDir.'/.htpasswd', $content."\n");
        FileTools::writeFile($htaccessFile, $htaccess);

        return $releaseDir.'/.htpasswd';
    }

    /** The normalized path of the password file: absolute and outside public/, the directory the web server delivers. */
    private static function fileOnServer(string $file): string
    {
        if (!str_starts_with($file, '/')) {
            throw new BuildException("WOCHENEINKAUF_HTPASSWD_FILE must be an absolute path on the server, got \"$file\".");
        }
        $file = FileTools::normalizePath($file);
        if (str_ends_with($file, '/public') || str_contains($file, '/public/')) {
            throw new BuildException('WOCHENEINKAUF_HTPASSWD_FILE must be outside public/, the document root is downloadable. Put the file in the release root, next to .env.local.php.');
        }

        return $file;
    }

    /** At least one entry, and every line that is neither empty nor a comment has the form USER:HASH, as htpasswd writes it. */
    private static function isPasswordFile(string $content): bool
    {
        $entries = 0;
        foreach (explode("\n", $content) as $line) {
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }
            if (1 !== preg_match('/^[A-Za-z0-9_.@-]+:\S+$/', $line)) {
                return false;
            }
            ++$entries;
        }

        return $entries > 0;
    }

    /**
     * The content of public/.htaccess with the rules in place of
     * "Require all granted". The marker starts the block, so --env-only over a
     * release that has the block already replaces it instead of adding a second one.
     */
    private static function rules(string $htaccess, string $htpasswdFile, string $apiPrefix, string $htaccessFile): string
    {
        // "/" is the empty prefix: the API paths start with "/". A prefix is
        // optional in the pattern: /shop/healthz and /healthz both pass.
        $prefix = preg_quote(rtrim($apiPrefix, '/'), '~');
        $block = str_replace(['<file>', '<regex-prefix>'], [$htpasswdFile, '' === $prefix ? '' : "($prefix)?"], self::RULES);
        $marker = strpos($htaccess, self::MARKER);

        if (false !== $marker) {
            return self::replaceBlock($htaccess, $block, $marker, $htaccessFile);
        }

        $grant = "\nRequire all granted\n";
        $count = substr_count($htaccess, $grant);
        if (1 !== $count) {
            throw new BuildException("Expected exactly one \"Require all granted\" line in $htaccessFile, found $count, so the password rules cannot replace it.");
        }

        return str_replace($grant, "\n".$block."\n", $htaccess);
    }

    /** The block of an earlier run ends with its second </RequireAny>; the rest of the file stays. */
    private static function replaceBlock(string $htaccess, string $block, int $marker, string $htaccessFile): string
    {
        $firstEnd = strpos($htaccess, '</RequireAny>', $marker);
        $end = false === $firstEnd ? false : strpos($htaccess, '</RequireAny>', $firstEnd + 1);
        if (false === $end) {
            throw new BuildException("Cannot find the end of the password block in $htaccessFile. Restore the file from the repository and build again.");
        }

        return substr($htaccess, 0, $marker).$block.substr($htaccess, $end + \strlen('</RequireAny>'));
    }
}

/** The web shell of the release: app/web/ is built from web/ before it is copied. */
final class WebClient
{
    /**
     * Makes sure app/web/index.html exists: built when $build is on, otherwise
     * it must be there already. Without $build, a warning names the sources
     * that changed after the build: the release would ship an outdated client.
     */
    public static function ensureBuilt(string $projectDir, bool $build): void
    {
        $index = $projectDir.'/app/web/index.html';
        if (!$build && is_file($index)) {
            $newer = self::newerSources($projectDir);
            if ($newer !== []) {
                $shown = array_slice($newer, 0, 3);
                $more = count($newer) > 3 ? sprintf(', and %d more', count($newer) - 3) : '';
                fwrite(STDERR, sprintf(
                    "Warning: app/web is older than the web client sources (%s%s). The release would ship the outdated client. Rebuild it with \"ddev exec npm --prefix web run build\" or pass --build-web.\n",
                    implode(', ', $shown),
                    $more,
                ));
            }
            return;
        }
        if (!$build) {
            throw new BuildException('app/web/index.html is missing. Build the web client with "ddev exec npm --prefix web run build" or pass --build-web.');
        }
        if (!is_dir($projectDir.'/web/node_modules')) {
            throw new BuildException('web/node_modules is missing. Run "ddev exec npm ci --prefix web" first.');
        }
        FileTools::assertExecutable('npm', 'npm is part of the ddev web container (nodejs_version in .ddev/config.yaml).');
        fwrite(STDOUT, "Building the web client...\n");
        FileTools::run(['npm', '--prefix', 'web', 'run', 'build'], $projectDir);
        if (!is_file($index)) {
            throw new BuildException('The web build finished without creating app/web/index.html.');
        }
    }

    /**
     * The files of the web client sources that changed after app/web/index.html
     * was built, relative to the project directory.
     *
     * @return list<string>
     */
    public static function newerSources(string $projectDir): array
    {
        $index = $projectDir.'/app/web/index.html';
        if (!is_file($index)) {
            return [];
        }
        $built = filemtime($index);
        if ($built === false) {
            return [];
        }
        $newer = [];
        $entries = ['index.html', 'build-worker.mjs', 'package.json', 'package-lock.json', 'vite.config.ts', 'tsconfig.json', 'src', 'public'];
        foreach ($entries as $entry) {
            $path = $projectDir.'/web/'.$entry;
            $files = match (true) {
                is_dir($path) => new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)),
                is_file($path) => [new SplFileInfo($path)],
                default => [],
            };
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo) {
                    continue;
                }
                $changed = filemtime($file->getPathname());
                if ($changed !== false && $changed > $built) {
                    $newer[] = substr($file->getPathname(), strlen($projectDir) + 1);
                }
            }
        }
        sort($newer);

        return $newer;
    }
}

/** Files, directories and external commands of the build. */
final class FileTools
{
    /** Fails when the command is not in PATH, with a hint on how to get it. */
    public static function assertExecutable(string $name, string $hint): void
    {
        $path = getenv('PATH');
        foreach (explode(PATH_SEPARATOR, $path === false ? '' : $path) as $dir) {
            if (is_executable(rtrim($dir, '/').'/'.$name)) {
                return;
            }
        }

        throw new BuildException("$name was not found in PATH. $hint");
    }
    /** Writes the file and sets its mode: .env.local.php is readable by its owner only. */
    public static function writeFile(string $file, string $text, int $mode = 0644): void
    {
        if (false === file_put_contents($file, $text)) {
            throw new BuildException("Cannot write $file.");
        }
        if (!chmod($file, $mode)) {
            throw new BuildException("Cannot set the mode of $file.");
        }
    }

    public static function copyFile(string $from, string $to): void
    {
        self::mkdir(dirname($to));
        if (!copy($from, $to)) {
            throw new BuildException("Cannot copy $from to $to.");
        }
    }

    /**
     * Copies a directory tree. Dotfiles except .htaccess are skipped, as are
     * the given top-level entries.
     *
     * @param list<string> $skip
     */
    public static function copyTree(string $from, string $to, array $skip = []): void
    {
        $entries = scandir($from);
        if ($entries === false) {
            throw new BuildException("Cannot read $from.");
        }
        self::mkdir($to);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || \in_array($entry, $skip, true)) {
                continue;
            }
            if (str_starts_with($entry, '.') && $entry !== '.htaccess') {
                continue;
            }
            if (is_dir($from.'/'.$entry)) {
                self::copyTree($from.'/'.$entry, $to.'/'.$entry);
                continue;
            }
            self::copyFile($from.'/'.$entry, $to.'/'.$entry);
        }
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!unlink($path)) {
                throw new BuildException("Cannot delete $path.");
            }

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        if ($entries === false) {
            throw new BuildException("Cannot read $path.");
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path.'/'.$entry);
            }
        }
        if (!rmdir($path)) {
            throw new BuildException("Cannot delete $path.");
        }
    }

    public static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BuildException("Cannot create directory $dir.");
        }
    }

    /**
     * Runs a command in the given directory with the output of this process.
     * The command is an array, so no shell is involved.
     *
     * @param list<string> $command
     */
    public static function run(array $command, string $cwd): void
    {
        $pipes = [];
        $process = proc_open($command, [1 => ['file', 'php://stdout', 'w'], 2 => ['file', 'php://stderr', 'w']], $pipes, $cwd, self::childEnvironment());
        if (!is_resource($process)) {
            throw new BuildException('Cannot start '.implode(' ', $command).'.');
        }
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new BuildException(sprintf('%s failed with exit code %d.', implode(' ', $command), $exitCode));
        }
    }

    /**
     * @return array<string, string>
     */
    private static function childEnvironment(): array
    {
        // ddev exec runs as root, and Composer asks for confirmation before it runs as root.
        return array_merge(getenv(), ['COMPOSER_ALLOW_SUPERUSER' => '1']);
    }

    /** The trimmed output of a git command, or null when git is not available or fails. */
    public static function git(string $arguments, string $projectDir): ?string
    {
        $lines = [];
        $exitCode = 0;
        exec('git -C '.escapeshellarg($projectDir).' '.$arguments.' 2>/dev/null', $lines, $exitCode);

        return $exitCode === 0 ? trim(implode("\n", $lines)) : null;
    }

    /** Resolves "." and ".." segments of an absolute path. */
    public static function normalizePath(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..' && $segments !== []) {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }

    /** A path relative to the project directory when it lies inside it. */
    public static function displayPath(string $projectDir, string $path): string
    {
        return str_starts_with($path, $projectDir.'/') ? substr($path, strlen($projectDir) + 1) : $path;
    }
}

/** A condition the build refuses: the message says what to change. */
final class BuildException extends \RuntimeException
{
}

final readonly class BuildOptions
{
    public function __construct(
        public string $envFile,
        public string $out,
        public bool $buildWeb,
        public bool $envOnly,
    ) {
    }
}

/*
 * The script runs when it is started. tests/Unit/ReleaseComposerJsonTest.php
 * includes the file to call ReleaseTree::releaseComposerJson() instead.
 */
$arguments = $_SERVER['argv'] ?? [];
$arguments = is_array($arguments) ? array_values(array_filter($arguments, 'is_string')) : [];
if (PHP_SAPI === 'cli' && realpath($arguments[0] ?? '') === __FILE__) {
    exit(BuildRelease::main(array_slice($arguments, 1), dirname(__DIR__)));
}
