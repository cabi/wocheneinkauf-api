<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\ExcessiveClassComplexity;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPMD\Rule\Naming\ShortMethodName;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Base class for the Pest tests.
 *
 * Every test binds to this WebTestCase subclass (see tests/Pest.php), so one
 * setUp()/tearDown() pair guarantees a fresh database, a fresh image directory
 * and a restored environment per test. PHPStan cannot see Pest's binding:
 * `$this`/`static::` inside a closure at file scope have no class, so the
 * helpers below are static and tests call them by class name. Helper names must
 * not start with `test`: PHPUnit collects any public method with that prefix as
 * a test method, and Pest then fails looking up a closure for it.
 *
 */
#[SuppressWarnings(ExcessiveClassComplexity::class)]
#[SuppressWarnings(TooManyPublicMethods::class)]
abstract class ApiTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    /**
     * A tiny but valid JPEG prefix; enough to pass the `FF D8 FF` signature
     * check and to be stored as a photo body.
     */
    public const JPEG = "\xff\xd8\xff\xe0"."\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    /** The list-code shape shared by all endpoints that return a code. */
    public const CODE_RE = '/^(?:[0-9a-hjkmnp-tv-z]{4}-){6}[0-9a-hjkmnp-tv-z]{2}$/';

    private static ?KernelBrowser $client = null;
    private static ?Connection $connection = null;
    private static ?Connection $secondConnection = null;
    private static string $imageDir = '';

    /** @var array<mixed>|null */
    private static ?array $savedEnv = null;

    /** @var array<mixed>|null */
    private static ?array $savedServer = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$client = null;
        self::$connection = null;
        self::$secondConnection = null;
        self::$savedEnv = $_ENV;
        self::$savedServer = $_SERVER;

        self::$imageDir = self::makeImageDir();
        self::withEnv(['WOCHENEINKAUF_IMAGES' => self::$imageDir]);

        self::applySchema();
        self::resetTables();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(self::$imageDir);

        if (self::$savedEnv !== null) {
            $_ENV = self::$savedEnv;
        }

        if (self::$savedServer !== null) {
            $_SERVER = self::$savedServer;
        }

        self::$client = null;
        self::$connection = null;
        self::$secondConnection = null;

        parent::tearDown();
    }

    public static function bootTestKernel(): KernelInterface
    {
        return self::bootKernel();
    }

    public static function serviceContainer(): Container
    {
        return self::getContainer();
    }

    public static function browser(): KernelBrowser
    {
        if (self::$client === null) {
            self::$client = self::createClient();
        }

        return self::$client;
    }

    /**
     * A browser whose kernel runs without debug mode, as in production. The
     * browser() client boots the kernel in debug mode.
     *
     * Boot the kernel with this method after withEnv(): the kernel reads the
     * environment when it boots. ApiTestCase::request() then uses this browser.
     */
    public static function browserWithoutDebug(): KernelBrowser
    {
        // A kernel without debug mode reuses a compiled container and a compiled
        // router without checking whether the sources changed, so both caches are
        // removed here. Debug kernels of parallel test runs write the same router
        // cache file from their current sources.
        $cacheDir = dirname(__DIR__, 2).'/var/cache/test';
        (new Filesystem())->remove([
            $cacheDir.'/App_KernelTestContainer.php',
            $cacheDir.'/url_matching_routes.php',
            $cacheDir.'/url_matching_routes.php.meta',
            $cacheDir.'/url_matching_routes.php.meta.json',
        ]);

        self::$client = self::createClient(['debug' => false, 'environment' => 'test']);

        return self::$client;
    }

    /**
     * Performs one request and returns the decoded response. An empty
     * `json` array is sent as `{}` (an empty object), like the Python tests'
     * `json={}`; an empty PHP array would otherwise be encoded as `[]`.
     * The `server` option holds raw server variables (for example REMOTE_ADDR);
     * they win over the ones derived from `headers`.
 *
     * @param array{
     *     json?: array<string, mixed>,
     *     raw?: string,
     *     query?: array<string, scalar|null>,
     *     headers?: array<string, string|list<string>>,
     *     server?: array<string, string>,
     * } $options
     */
    public static function request(string $method, string $uri, array $options = []): ApiResponse
    {
        $json = $options['json'] ?? null;
        $raw = $options['raw'] ?? null;
        $query = $options['query'] ?? [];
        $headers = $options['headers'] ?? [];

        if ($query !== []) {
            $uri .= (str_contains($uri, '?') ? '&' : '?').http_build_query($query);
        }

        $client = self::browser();
        $server = array_merge(self::serverFromHeaders($headers), $options['server'] ?? []);

        if ($json !== null && $json !== []) {
            $client->jsonRequest($method, $uri, $json, $server);
        }

        if ($json === []) {
            // An empty object, like the Python tests' json={}; jsonRequest() would send [].
            $client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'] + $server, '{}');
        }

        if ($json === null) {
            $client->request($method, $uri, [], [], $server, $raw);
        }
        $response = $client->getResponse();
        $content = $response->getContent();

        return new ApiResponse(
            $response->getStatusCode(),
            self::responseHeaders($response->headers->all()),
            self::jsonBody($content),
            $content === false ? '' : $content,
        );
    }

    /**
     * Header builder for the `X-Wocheneinkauf-List` request header.
     *
     * @return array<string, string>
     */
    #[SuppressWarnings(ShortMethodName::class)]
    public static function h(string $code): array
    {
        return ['X-Wocheneinkauf-List' => $code];
    }

    /**
     * Header builder for the `X-Wocheneinkauf-Bundle` request header.
     *
     * @return array<string, string>
     */
    public static function bundle(string $token): array
    {
        return ['X-Wocheneinkauf-Bundle' => $token];
    }

    /**
     * Header builder for the `X-Wocheneinkauf-Target-List` request header.
     *
     * @return array<string, string>
     */
    public static function target(string $code): array
    {
        return ['X-Wocheneinkauf-Target-List' => $code];
    }

    public static function createList(string $name = 'Familie'): string
    {
        $response = self::request('POST', '/lists', ['json' => ['name' => $name]]);
        self::assertStatusCode($response, 201);

        $code = $response->json['code'] ?? null;
        if (! is_string($code)) {
            throw new RuntimeException('POST /lists did not return a list code string.');
        }

        return $code;
    }

    /**
     * @param array<string, mixed> $fields extra item fields (author, photo_id, note, emoji, ...)
     *
     * @return array<string, mixed>
     */
    public static function addItem(string $text, string $code, array $fields = []): array
    {
        $response = self::request('POST', '/items', [
            'json' => array_merge(['text' => $text], $fields),
            'headers' => self::h($code),
        ]);
        self::assertStatusCode($response, 200);

        return $response->json;
    }

    /**
     * @param array<string, scalar|null> $query
     * @param string|null                $contentType null sends no Content-Type, the Python tests upload bare bytes
     *
     * @return array<string, mixed>
     */
    public static function uploadPhoto(string $bytes, string $code, array $query = [], ?string $contentType = 'image/jpeg'): array
    {
        $headers = self::h($code);
        if ($contentType !== null) {
            $headers = ['Content-Type' => $contentType] + $headers;
        }

        $response = self::request('POST', '/photos', [
            'raw' => $bytes,
            'query' => $query,
            'headers' => $headers,
        ]);
        self::assertStatusCode($response, 200);

        return $response->json;
    }

    /**
     * @return array<string, mixed>
     */
    public static function events(string $code, int $since = 0): array
    {
        $response = self::request('GET', '/events', [
            'query' => ['since' => $since],
            'headers' => self::h($code),
        ]);
        self::assertStatusCode($response, 200);

        return $response->json;
    }

    public static function assertStatusCode(ApiResponse $response, int $status): void
    {
        self::assertSame($status, $response->status);
    }

    public static function assertDetail(ApiResponse $response, string $detail): void
    {
        self::assertSame($detail, $response->json['detail'] ?? null);
    }

    /**
     * Overrides an environment variable for the current test.
     *
     * The `%env(resolve:...)%` processor reads `$_ENV` first and `$_SERVER`
     * second, so both superglobals are set here; the next `browser()` boot reads
     * the new value. Call this before the first request of a test.
     *
     * @param array<string, scalar|null> $overrides
     */
    public static function withEnv(array $overrides): void
    {
        foreach ($overrides as $name => $value) {
            $_ENV[$name] = (string) $value;
            $_SERVER[$name] = (string) $value;
        }
    }

    /**
     * A second raw DBAL connection to the test database: the seam store tests
     * use to simulate a concurrent writer on its own transaction.
     */
    public static function secondConnection(): Connection
    {
        if (self::$secondConnection === null) {
            self::$secondConnection = self::openConnection();
        }

        return self::$secondConnection;
    }

    private static function connection(): Connection
    {
        if (self::$connection === null) {
            self::$connection = self::openConnection();
        }

        return self::$connection;
    }

    private static function openConnection(): Connection
    {
        $dsn = $_ENV['DATABASE_URL'] ?? $_SERVER['DATABASE_URL'] ?? null;
        if (! is_string($dsn) || $dsn === '') {
            throw new RuntimeException('DATABASE_URL is not set.');
        }

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($dsn));
    }

/** Applies tests/Support/schema.sql (CREATE TABLE IF NOT EXISTS); public so a test can restore a table it dropped. */
    public static function applySchema(): void
    {
        $sql = file_get_contents(__DIR__.'/Support/schema.sql');
        if ($sql === false) {
            throw new RuntimeException('Cannot read tests/Support/schema.sql.');
        }

        foreach (self::splitStatements($sql) as $statement) {
            self::connection()->executeStatement($statement);
        }
    }

    private static function resetTables(): void
    {
        $connection = self::connection();

        foreach (['item_transfers', 'items', 'photos', 'bundles', 'lists', 'rate_buckets'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        foreach (['lists', 'photos', 'items', 'bundles'] as $table) {
            $connection->executeStatement('ALTER TABLE '.$table.' AUTO_INCREMENT = 1');
        }
    }

    /**
     * @return list<string>
     */
    private static function splitStatements(string $sql): array
    {
        $statements = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $sql)) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }

            $statements[] = $line;
        }

        $split = array_map('trim', explode(';', implode("\n", $statements)));

        return array_values(array_filter($split, static fn (string $statement): bool => $statement !== ''));
    }

    /**
     * A header with a list of values is sent repeated, once per value.
     *
     * @param array<string, string|list<string>> $headers
     *
     * @return array<string, string|list<string>>
     */
    private static function serverFromHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $server[$key] = $value;
                continue;
            }

            $server['HTTP_'.$key] = $value;
        }

        return $server;
    }

    /**
     * @param array<array-key, list<string|null>> $headers
     *
     * @return array<string, string>
     */
    private static function responseHeaders(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $values) {
            $flat[(string) $name] = implode(', ', $values);
        }

        return $flat;
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonBody(string|false $content): array
    {
        if ($content === false) {
            return [];
        }

        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            return [];
        }

        $json = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $json[$key] = $value;
            }
        }

        return $json;
    }

    private static function makeImageDir(): string
    {
        $dir = sys_get_temp_dir().'/wocheneinkauf-test-'.bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($dir);

        return $dir;
    }
}
