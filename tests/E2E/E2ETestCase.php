<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\Design\ExcessiveClassComplexity;
use PHPMD\Rule\Design\TooManyPublicMethods;
use PHPMD\Rule\Naming\ShortMethodName;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Base class for black-box tests against a running server.
 *
 * WOCHENEINKAUF_E2E_URL is the base URL including the API prefix, for example
 * https://wocheneinkauf-api-stage.ddev.site or http://127.0.0.1:8099/einkauf.
 * Without it every test is skipped.
 *
 * WOCHENEINKAUF_E2E_TOKEN is the setup token. When /healthz reports a pending
 * migration, the first test calls POST /setup/migrate once per PHP process.
 *
 * E2E_WEB_PASSWORD=1 says that the web client asks for the password of the
 * stage: WebPasswordTest runs then, and a request to a web path sends the login
 * with the options of WebPassword::auth() (tests/E2E/WebPassword.php).
 * @phpstan-type Options array{json?: array<string, mixed>, raw?: string, query?: array<string, string>, headers?: array<string, string>, maxRedirects?: int, auth?: string}
 */
#[Group('e2e')]
/*
 * The complexity comes from the typed readers, which fail the test with a
 * message instead of raising a PHP error; every helper stays small.
 */
#[SuppressWarnings(ExcessiveClassComplexity::class)]
#[SuppressWarnings(TooManyPublicMethods::class)]
abstract class E2ETestCase extends TestCase
{
    /** A body with the JPEG signature, which is all the server checks. */
    public const JPEG = "\xff\xd8\xff\xe0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0"."\0";

    public const CODE_RE = '/^(?:[0-9a-hjkmnp-tv-z]{4}-){6}[0-9a-hjkmnp-tv-z]{2}$/';

    private const SKIP_MESSAGE = 'Set WOCHENEINKAUF_E2E_URL to run the E2E tests, for example '
        .'https://wocheneinkauf-api-stage.ddev.site or http://127.0.0.1:8099/einkauf';

    private static string $baseUrl;

    private static HttpClientInterface $client;

    private static bool $prepared = false;

    /** @var array<string, string> */
    private static array $lists = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $url = trim((string) getenv('WOCHENEINKAUF_E2E_URL'));

        if ('' === $url) {
            self::markTestSkipped(self::SKIP_MESSAGE);
        }

        self::$baseUrl = rtrim($url, '/');

        if (!isset(self::$client)) {
            // The original client treats a redirect as an error, so redirects are returned and never followed.
            self::$client = HttpClient::create(['headers' => ['Accept' => 'application/json'], 'max_redirects' => 0]);
        }

        if (!self::$prepared) {
            self::$prepared = true;
            self::prepareServer();
        }
    }

    /**
     * Sends one request to the server under test.
     *
     * @param Options $options
     */
    public static function request(string $method, string $uri, array $options = []): E2EResponse
    {
        return self::parse(self::$client->request($method, self::url($uri), self::options($options)));
    }

    /**
     * Sends requests in parallel and returns the responses in the same order.
     *
     * Every entry is a request() argument list: [method, uri, options].
     *
     * @param list<array{string, string, 2?: Options}> $requests
     *
     * @return list<E2EResponse>
     */
    public static function concurrently(array $requests): array
    {
        $responses = array_map(
            static fn (array $arguments): ResponseInterface => self::$client->request(
                $arguments[0],
                self::url($arguments[1]),
                self::options($arguments[2] ?? []),
            ),
            $requests,
        );

        return array_map(self::parse(...), $responses);
    }

    /** @return array<string, string> */
    #[SuppressWarnings(ShortMethodName::class)]
    public static function h(string $code): array
    {
        return ['X-Wocheneinkauf-List' => $code];
    }

    /** @return array<string, string> */
    public static function bundle(string $token): array
    {
        return ['X-Wocheneinkauf-Bundle' => $token];
    }

    /** @return array<string, string> */
    public static function target(string $code): array
    {
        return ['X-Wocheneinkauf-Target-List' => $code];
    }

    public static function baseUrl(): string
    {
        return self::$baseUrl;
    }

    /**
     * Creates a list and returns its code.
     */
    public static function createList(string $name = 'Familie'): string
    {
        $response = self::request('POST', '/lists', ['json' => ['name' => $name]]);

        self::assertSame(201, $response->status, $response->raw);

        return self::strVal($response->json['code'] ?? null);
    }

    /**
     * Returns the code of the list shared by all tests with the same role, emptied.
     *
     * Creating lists is limited per IP address (10 per hour), so the suite
     * shares a few lists instead of creating one per test.
     */
    public static function list(string $role = 'default'): string
    {
        if (!isset(self::$lists[$role])) {
            self::$lists[$role] = self::createList(ucfirst($role).' '.bin2hex(random_bytes(4)));
        }

        $code = self::$lists[$role];
        $list = self::request('GET', '/list', ['headers' => self::h($code)]);

        self::assertSame(200, $list->status, $list->raw);

        $items = self::items($list);
        $open = array_values(array_filter($items, static fn (array $item): bool => true !== $item['done']));

        if ([] !== $open) {
            $marked = self::concurrently(array_map(
                static fn (array $item): array => ['PATCH', '/items/'.self::intVal($item['id']), ['json' => ['done' => true], 'headers' => self::h($code)]],
                $open,
            ));

            foreach ($marked as $response) {
                self::assertSame(200, $response->status, $response->raw);
            }
        }

        if ([] !== $items) {
            $cleared = self::request('DELETE', '/items', ['query' => ['done' => 'true'], 'headers' => self::h($code)]);

            self::assertSame(200, $cleared->status, $cleared->raw);
        }

        return $code;
    }

    /**
     * Adds an item and returns the first created item.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public static function addItem(string $text, string $code, array $fields = []): array
    {
        $response = self::request('POST', '/items', ['json' => ['text' => $text, ...$fields], 'headers' => self::h($code)]);

        self::assertSame(200, $response->status, $response->raw);

        return self::created($response)[0];
    }

    /**
     * Uploads a JPEG and returns the JSON body.
     *
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    public static function uploadPhoto(string $bytes, string $code, array $query = [], string $contentType = 'image/jpeg'): array
    {
        $response = self::request('POST', '/photos', ['raw' => $bytes, 'query' => $query, 'headers' => self::h($code) + ['Content-Type' => $contentType]]);

        self::assertSame(200, $response->status, $response->raw);

        return $response->json;
    }

    /**
     * Waits for a change after the revision and returns the JSON body.
     *
     * @return array<string, mixed>
     */
    public static function events(string $code, int $since = 0): array
    {
        $response = self::request('GET', '/events', ['query' => ['since' => (string) $since], 'headers' => self::h($code)]);

        self::assertSame(200, $response->status, $response->raw);

        return $response->json;
    }

    public static function assertStatusCode(E2EResponse $response, int $status): void
    {
        self::assertSame($status, $response->status, $response->raw);
    }

    public static function assertDetail(E2EResponse $response, string $detail): void
    {
        self::assertSame($detail, $response->json['detail'] ?? null, $response->raw);
    }

    public static function intVal(mixed $value): int
    {
        if (!\is_int($value)) {
            Assert::fail('Expected an int, got '.get_debug_type($value));
        }

        return $value;
    }

    public static function strVal(mixed $value): string
    {
        if (!\is_string($value)) {
            Assert::fail('Expected a string, got '.get_debug_type($value));
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(mixed $value): array
    {
        if (!\is_array($value)) {
            Assert::fail('Expected an object, got '.get_debug_type($value));
        }

        $row = [];

        foreach ($value as $key => $field) {
            if (!\is_string($key)) {
                Assert::fail('Expected an object, got a list');
            }

            $row[$key] = $field;
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            Assert::fail('Expected a list, got '.get_debug_type($value));
        }

        return array_map(self::row(...), $value);
    }

    public static function revision(E2EResponse $response): int
    {
        return self::intVal($response->json['revision'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function created(E2EResponse $response): array
    {
        return self::rows($response->json['created'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function items(E2EResponse $response): array
    {
        return self::rows($response->json['items'] ?? null);
    }

    /**
     * @return list<string>
     */
    public static function texts(E2EResponse $list): array
    {
        return array_map(self::strVal(...), array_column(self::items($list), 'text'));
    }

    private static function prepareServer(): void
    {
        $token = trim((string) getenv('WOCHENEINKAUF_E2E_TOKEN'));

        if ('' === $token) {
            return;
        }

        $health = self::request('GET', '/healthz');

        if (503 !== $health->status || 'schema_outdated' !== ($health->json['detail'] ?? null)) {
            return;
        }

        self::request('POST', '/setup/migrate', ['json' => ['token' => $token]]);
    }

    private static function url(string $uri): string
    {
        return 1 === preg_match('/^https?:\/\//', $uri) ? $uri : self::$baseUrl.$uri;
    }

    /**
     * @param Options $options
     *
     * @return array<string, mixed>
     */
    private static function options(array $options): array
    {
        $symfony = ['headers' => $options['headers'] ?? []];

        if (isset($options['query'])) {
            $symfony['query'] = $options['query'];
        }

        if (isset($options['raw'])) {
            $symfony['body'] = $options['raw'];
        }
        if (isset($options['json'])) {
            $symfony['json'] = $options['json'];
        }

        if (isset($options['maxRedirects'])) {
            $symfony['max_redirects'] = $options['maxRedirects'];
        }

        if (isset($options['auth'])) {
            $symfony['auth_basic'] = $options['auth'];
        }

        return $symfony;
    }

    private static function parse(ResponseInterface $response): E2EResponse
    {
        try {
            $status = $response->getStatusCode();
            $raw = $response->getContent(false);
            // The non-throwing variants keep 4xx and 5xx responses readable.
            $responseHeaders = $response->getHeaders(false);
        } catch (TransportExceptionInterface $e) {
            throw new \RuntimeException("HTTP request failed: {$e->getMessage()}", 0, $e);
        }

        $headers = [];

        foreach ($responseHeaders as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }

        $json = [];

        if (str_starts_with($raw, '{')) {
            try {
                $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = null;
            }

            if (\is_array($decoded) && !array_is_list($decoded)) {
                $json = self::row($decoded);
            }
        }

        return new E2EResponse($status, $headers, $json, $raw);
    }
}
