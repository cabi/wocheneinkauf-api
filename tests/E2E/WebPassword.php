<?php

declare(strict_types=1);

namespace App\Tests\E2E;

/**
 * The password of the web client on the stage (docs/08-deployment.md,
 * "Password for the web client"). `make release-stage WEB_PASSWORD=1` builds
 * the release of the stage with the password file below, and `make test-e2e
 * WEB_PASSWORD=1` sets E2E_WEB_PASSWORD. Without the variable the methods
 * behave as if there were no password, so the same tests run against a stage
 * without one.
 */
final class WebPassword
{
    /**
     * The line of the password file: user e2e, password e2e. The Makefile
     * reads this line for `make release-stage WEB_PASSWORD=1`, so the hash
     * lives here only.
     *
     * Generated with: docker run --rm httpd:2.4-alpine htpasswd -nbBC 10 e2e e2e
     */
    public const HASH = 'e2e:$2y$10$gt2vEUOn2yjrBp.t79evvulRz9p6Yrh1oSUlXiSKL5Os2A3mYejjy';

    /** The login of the stage as the option "auth" of E2ETestCase::request() sends it. */
    public const LOGIN = 'e2e:e2e';

    /** Whether the server asks for the password: the Makefile sets E2E_WEB_PASSWORD=1 for a release built with WEB_PASSWORD=1. */
    public static function enabled(): bool
    {
        return '1' === getenv('E2E_WEB_PASSWORD');
    }

    /**
     * The request options with the login, for a request to a web path. Without
     * the password they are empty, so the same test runs against a stage with
     * and without the password.
     *
     * @return array{auth?: string}
     */
    public static function auth(): array
    {
        return self::enabled() ? ['auth' => self::LOGIN] : [];
    }

    /** The absolute URL of a path of the web client, which is served at the origin of the base URL whatever the API prefix is. */
    public static function url(string $path): string
    {
        return (string) preg_replace('{^(https?://[^/]+).*$}s', '$1', E2ETestCase::baseUrl()).'/'.ltrim($path, '/');
    }
}
