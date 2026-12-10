<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;
use App\Tests\E2E\WebPassword;
use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

/*
 * The web client behind a password while the API stays open
 * (docs/08-deployment.md, "Password for the web client"). `make
 * release-stage WEB_PASSWORD=1` builds the release of the stage with the
 * password on (WebPassword::HASH), and `make test-e2e WEB_PASSWORD=1` sets
 * E2E_WEB_PASSWORD. Without the variable the tests are skipped, so the same
 * suite runs against a stage without the password.
 */

beforeEach(function (): void {
    if (!WebPassword::enabled()) {
        Assert::markTestSkipped('The server asks for no password: start the stage with `make release-stage WEB_PASSWORD=1` and run `make test-e2e WEB_PASSWORD=1`.');
    }
});

it('asks for the password on the web shell', function (): void {
    $response = E2ETestCase::request('GET', WebPassword::url('/'));

    Assert::assertSame(401, $response->status, $response->raw);
    Assert::assertSame('Basic realm="Wocheneinkauf"', $response->headers['www-authenticate'] ?? null);
});

it('serves the web shell with the password', function (): void {
    $response = E2ETestCase::request('GET', WebPassword::url('/'), WebPassword::auth());

    Assert::assertSame(200, $response->status, $response->raw);
    Assert::assertStringStartsWith('text/html', $response->headers['content-type'] ?? '', 'the shell is HTML');
});

it('asks for the password on the manifest and the service worker', function (string $path): void {
    $without = E2ETestCase::request('GET', WebPassword::url($path));
    $with = E2ETestCase::request('GET', WebPassword::url($path), WebPassword::auth());

    Assert::assertSame(401, $without->status, "GET $path without the password");
    Assert::assertSame(200, $with->status, "GET $path with the password");
})->with(['/manifest.webmanifest', '/sw.js']);

it('refuses a wrong password', function (): void {
    $response = E2ETestCase::request('GET', WebPassword::url('/'), ['auth' => 'e2e:wrong']);

    Assert::assertSame(401, $response->status, $response->raw);
    Assert::assertSame('Basic realm="Wocheneinkauf"', $response->headers['www-authenticate'] ?? null);
});

it('answers every API path without the password', function (string $method, string $path): void {
    // The migration endpoint answers 401 itself for a wrong token, so it gets the right one.
    $options = '/setup/migrate' === $path ? ['json' => ['token' => (string) getenv('WOCHENEINKAUF_E2E_TOKEN')]] : [];

    $response = E2ETestCase::request($method, $path, $options);

    Assert::assertNotSame(401, $response->status, "$method $path asks for the HTTP password: the regular expression of the password rules in tools/build-release.php lacks the path.");
    Assert::assertArrayNotHasKey('www-authenticate', $response->headers, "$method $path asks for the HTTP password");
})->with(apiPaths());

it('asks for the password on an unknown path', function (): void {
    $response = E2ETestCase::request('GET', WebPassword::url('/no/such/path'));

    Assert::assertSame(401, $response->status, $response->raw);
});

it('needs no password on the one-time script of a deployment', function (): void {
    $response = E2ETestCase::request('POST', WebPassword::url('/unpack-'.str_repeat('a1', 16).'.php'), ['json' => ['token' => 'wrong', 'mode' => 'deploy']]);

    // No script is uploaded here, so the application answers 404. A 401 would stop the deployment of GitHub Actions.
    Assert::assertNotSame(401, $response->status, $response->raw);
});

it('asks for the password on a path that only looks like the deployment script', function (): void {
    $response = E2ETestCase::request('GET', WebPassword::url('/unpack-'.str_repeat('a1', 15).'.php'));

    Assert::assertSame(401, $response->status, $response->raw);
});

/**
 * Every request of the API: the paths of docs/02-openapi.yaml with their
 * methods, {…} replaced by samples, and POST /setup/migrate. This is the net
 * that catches a new API route missing in the regular expression of the
 * password rules.
 *
 * @return list<array{string, string}>
 */
function apiPaths(): array
{
    $document = Yaml::parseFile(dirname(__DIR__, 2).'/docs/02-openapi.yaml');
    Assert::assertIsArray($document, 'the OpenAPI document holds an object');
    $paths = $document['paths'] ?? [];
    Assert::assertIsArray($paths, 'paths of the OpenAPI document is an object');

    $requests = [];
    foreach ($paths as $path => $operations) {
        // GET / is the web shell (WebShellController), which asks for the password.
        if ('/' === $path) {
            continue;
        }
        Assert::assertIsArray($operations, "the path $path holds its operations");
        foreach (array_keys($operations) as $method) {
            $requests[] = [strtoupper((string) $method), strtr((string) $path, ['{item_id}' => '1', '{photo_id}' => '1', '{name}' => 'x.jpg'])];
        }
    }
    $requests[] = ['POST', '/setup/migrate'];

    return $requests;
}
