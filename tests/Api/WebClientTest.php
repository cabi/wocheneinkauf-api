<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use PHPUnit\Framework\Assert;

/*
 * Ports of tests/test_api.py and tests/test_webclient.py (wocheneinkauf-api-docker):
 *
 * - test_landing_page (test_api.py:682)
 * - test_landing_escapes_api_url (test_api.py:690)
 * - test_api_prefix (test_api.py:697)
 * - test_web_shell_and_api (test_webclient.py:8)
 * - test_prefix_and_missing_build (test_webclient.py:22)
 * - test_private_responses_are_not_cached (test_webclient.py:33)
 * - test_shell_supplies_actual_poll_interval (test_webclient.py:41)
 *
 * The Python tests build the web client into a temporary directory and point
 * `webclient.WEB_DIR` at it. The port has no setting for the web directory: the
 * plan serves the shell from `app/web/`, the gitignored Vite output directory.
 * WebClientTestHelpers writes the same two fixture files there before each test
 * and puts the directory back afterwards (an existing build is restored byte for
 * byte). These tests cannot run at the same time as a process that uses `app/web/`.
 */

final class WebClientTestHelpers
{
    private const INDEX = '<!doctype html><html><body>Wocheneinkauf<div id="app"></div><script src="./assets/main-12345678.js"></script></body></html>';
    private const SCRIPT = 'console.log("shell")';

    /** @var array<string, string|null> previous content per file; null means the file did not exist */
    private static array $backup = [];

    /** @var list<string> directories the tests created, outermost first */
    private static array $createdDirs = [];

    public static function webDir(): string
    {
        return dirname(__DIR__, 2).'/app/web';
    }

    /** Writes the index.html and the hashed asset of the `web_build` fixture. */
    public static function install(): void
    {
        self::write(self::webDir().'/index.html', self::INDEX);
        self::write(self::webDir().'/assets/main-12345678.js', self::SCRIPT);
    }

    /** Writes a further asset next to the fixture files, restored by restore(). */
    public static function writeAsset(string $file, string $content): void
    {
        self::write(self::webDir().'/assets/'.$file, $content);
    }

    public static function writeIndex(string $html): void
    {
        self::write(self::webDir().'/index.html', $html);
    }

    public static function removeIndex(): void
    {
        $path = self::webDir().'/index.html';
        self::remember($path);

        if (is_file($path)) {
            unlink($path);
        }
    }

    public static function restore(): void
    {
        foreach (self::$backup as $path => $content) {
            if ($content === null) {
                if (is_file($path)) {
                    unlink($path);
                }

                continue;
            }

            file_put_contents($path, $content);
        }

        foreach (array_reverse(self::$createdDirs) as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $entries = scandir($dir);
            Assert::assertNotFalse($entries, "cannot read $dir");

            if (array_diff($entries, ['.', '..']) === []) {
                rmdir($dir);
            }
        }

        self::$backup = [];
        self::$createdDirs = [];
    }

    /** `new_list` of test_api.py: creates a list under a prefix and returns its code. */
    public static function createList(string $prefix, string $name): string
    {
        $response = ApiTestCase::request('POST', $prefix.'/lists', ['json' => ['name' => $name]]);
        ApiTestCase::assertStatusCode($response, 201);
        $code = $response->json['code'] ?? null;
        Assert::assertIsString($code, 'POST /lists did not return a code');

        return $code;
    }

    /** The number of elements in a decoded JSON list. */
    public static function countOf(mixed $value): int
    {
        Assert::assertIsArray($value, 'the value is not a list');

        return count($value);
    }

    private static function remember(string $path): void
    {
        if (array_key_exists($path, self::$backup)) {
            return;
        }

        $content = is_file($path) ? file_get_contents($path) : null;
        self::$backup[$path] = $content === false ? '' : $content;
    }

    private static function write(string $path, string $content): void
    {
        self::remember($path);

        $missing = [];
        for ($dir = dirname($path); ! is_dir($dir); $dir = dirname($dir)) {
            array_unshift($missing, $dir);
        }

        foreach ($missing as $dir) {
            mkdir($dir);
            self::$createdDirs[] = $dir;
        }

        file_put_contents($path, $content);
    }
}

beforeEach(function (): void {
    WebClientTestHelpers::install();
});

afterEach(function (): void {
    WebClientTestHelpers::restore();
});

describe('test_api.py', function (): void {
    it('test_landing_page — GET / serves the web shell with its security headers', function (): void {
        $response = ApiTestCase::request('GET', '/');
        ApiTestCase::assertStatusCode($response, 200);

        expect($response->raw)->toContain('id="app"')
            ->and($response->headers['content-security-policy'] ?? '')->toContain("connect-src 'self'")
            ->and($response->headers['referrer-policy'] ?? null)->toBe('no-referrer');
    });

    it('test_landing_escapes_api_url — a hostile API URL never reaches the shell HTML', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_API_URL' => 'https://x.example/"</script><img src=x onerror=alert(1)>']);
        $response = ApiTestCase::request('GET', '/');
        // The Python test checks only that the tag is absent, which an error page passes too.
        ApiTestCase::assertStatusCode($response, 200);

        expect($response->raw)->not->toContain('<img src=x');
    });

    it('test_api_prefix — every route moves under the configured API prefix', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'api']);

        expect(ApiTestCase::request('GET', '/api/healthz')->json)->toBe(['ok' => true]);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/healthz'), 404);

        $code = WebClientTestHelpers::createList('/api', 'Familie');
        $added = ApiTestCase::request('POST', '/api/items', ['json' => ['text' => 'Milch'], 'headers' => ApiTestCase::h($code)]);
        expect(WebClientTestHelpers::countOf($added->json['created'] ?? null))->toBe(1);

        $list = ApiTestCase::request('GET', '/api/list', ['headers' => ApiTestCase::h($code)]);
        expect(WebClientTestHelpers::countOf($list->json['items'] ?? null))->toBe(1);

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list', ['headers' => ApiTestCase::h($code)]), 404);
        expect(ApiTestCase::request('GET', '/api/')->raw)->toContain('id="app"')
            ->and(ApiTestCase::request('GET', '/api/info')->json)->toHaveKey('api_url');
    });
});

describe('test_webclient.py', function (): void {
    it('test_web_shell_and_api — the shell, the API and unknown routes answer side by side', function (): void {
        $root = ApiTestCase::request('GET', '/');
        ApiTestCase::assertStatusCode($root, 200);

        expect($root->raw)->toContain('id="app"')
            ->and($root->headers['content-security-policy'] ?? '')->toContain("connect-src 'self'")
            ->and($root->headers['cache-control'] ?? null)->toBe('no-cache')
            ->and(ApiTestCase::request('GET', '/info')->json)->toHaveKey('api_url');

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/list'), 404);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/missing'), 404);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/assets/missing.js'), 404);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/assets/main-12345678.js'), 200);
    });

    it('test_prefix_and_missing_build — the shell follows the API prefix and a missing build answers 503', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);

        // The browser follows redirects by default; the Python test sees the redirect itself.
        $browser = ApiTestCase::browser();
        $browser->followRedirects(false);
        try {
            $redirect = ApiTestCase::request('GET', '/einkauf')->status;
        } finally {
            $browser->followRedirects(true);
        }
        expect($redirect)->toBeIn([307, 308], 'GET /einkauf must redirect to /einkauf/ with 307 or 308');

        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/einkauf/'), 200);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/einkauf/assets/main-12345678.js'), 200);
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/info'), 404);

        WebClientTestHelpers::removeIndex();
        ApiTestCase::assertStatusCode(ApiTestCase::request('GET', '/einkauf/'), 503);
        expect(ApiTestCase::request('GET', '/einkauf/healthz')->json)->toBe(['ok' => true]);
    });

    it('test_private_responses_are_not_cached — list responses carry Cache-Control: no-store', function (): void {
        foreach (['/list', '/events', '/images/missing.jpg'] as $path) {
            expect(ApiTestCase::request('GET', $path)->headers['cache-control'] ?? null)->toBe('no-store', "GET $path must answer with Cache-Control: no-store");
        }

        $created = ApiTestCase::request('POST', '/lists', ['json' => ['name' => 'Test']]);
        expect($created->headers['cache-control'] ?? null)->toBe('no-store');
    });

    it('test_shell_supplies_actual_poll_interval — the shell gets the configured long-poll seconds', function (): void {
        WebClientTestHelpers::writeIndex('<meta name="wocheneinkauf-poll-seconds" content="__WOCHENEINKAUF_POLL_SECONDS__">');
        ApiTestCase::withEnv(['WOCHENEINKAUF_LONG_POLL_SECONDS' => '123']);

        expect(ApiTestCase::request('GET', '/')->raw)->toContain('content="123"');
        expect(ApiTestCase::request('GET', '/')->raw)->toContain('content="123"');
    });

    it('extra: a missing asset answers FastAPI\'s bare 404 without the shell\'s headers, a served asset keeps them (webclient.py:46)', function (): void {
        $missing = ApiTestCase::request('GET', '/assets/missing.js');
        expect($missing->status)->toBe(404)
            ->and($missing->raw)->toBe('{"detail":"Not Found"}')
            ->and($missing->headers)->not->toHaveKeys(['content-security-policy', 'referrer-policy', 'x-content-type-options', 'cache-control']);

        $asset = ApiTestCase::request('GET', '/assets/main-12345678.js');
        expect($asset->status)->toBe(200)
            ->and($asset->headers['cache-control'] ?? null)->toBe('public, max-age=31536000, immutable')
            ->and($asset->headers['content-security-policy'] ?? null)->toContain("default-src 'none'")
            ->and($asset->headers['referrer-policy'] ?? null)->toBe('no-referrer')
            ->and($asset->headers['x-content-type-options'] ?? null)->toBe('nosniff');
    });

    it('extra: an asset carries the content type of its file name, with the charset for text (starlette StaticFiles)', function (): void {
        // Content that libmagic alone classifies as plain text.
        WebClientTestHelpers::writeAsset('main-87654321.css', 'body{color:red}');
        WebClientTestHelpers::writeAsset('unknown.zzz', 'whatever');

        $script = ApiTestCase::request('GET', '/assets/main-12345678.js');
        expect($script->status)->toBe(200)
            ->and($script->headers['content-type'] ?? null)->toBe('text/javascript; charset=utf-8');

        $style = ApiTestCase::request('GET', '/assets/main-87654321.css');
        expect($style->status)->toBe(200)
            ->and($style->headers['content-type'] ?? null)->toBe('text/css; charset=utf-8')
            ->and($style->headers['cache-control'] ?? null)->toBe('public, max-age=31536000, immutable');

        $unknown = ApiTestCase::request('GET', '/assets/unknown.zzz');
        expect($unknown->status)->toBe(200)
            ->and($unknown->headers['content-type'] ?? null)->toBe('text/plain; charset=utf-8')
            ->and($unknown->headers['cache-control'] ?? null)->toBe('no-cache');
    });

    it('extra: the bare API prefix redirects with 308 and an empty body, as webclient.py:43 does', function (): void {
        ApiTestCase::withEnv(['WOCHENEINKAUF_API_PREFIX' => 'einkauf']);
        $browser = ApiTestCase::browser();
        $browser->followRedirects(false);

        try {
            $redirect = ApiTestCase::request('GET', '/einkauf');
        } finally {
            $browser->followRedirects(true);
        }

        expect($redirect->status)->toBe(308)
            ->and($redirect->raw)->toBe('')
            ->and($redirect->headers['location'] ?? null)->toBe('/einkauf/')
            ->and($redirect->headers['content-length'] ?? null)->toBe('0')
            ->and($redirect->headers)->not->toHaveKey('content-type');
    });
});
