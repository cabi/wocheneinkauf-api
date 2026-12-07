<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

describe('HSTS', function (): void {
    it('extra: sends Strict-Transport-Security on every secure answer while DEFAULT_URI is an https address', function (): void {
        ApiTestCase::withEnv(['DEFAULT_URI' => 'https://example.org']);
        $secure = ['server' => ['HTTPS' => 'on', 'SERVER_PORT' => '443']];
        $cases = [['GET', '/healthz', 200, $secure], ['POST', '/lists', 422, ['json' => []] + $secure], ['GET', '/nonexistent', 404, $secure]];

        foreach ($cases as [$method, $uri, $status, $options]) {
            $response = ApiTestCase::request($method, $uri, $options);
            expect($response->status)->toBe($status)
                ->and($response->headers['strict-transport-security'] ?? null)->toBe('max-age=31536000');
        }
    });

    it('extra: sends no Strict-Transport-Security over plain HTTP', function (): void {
        ApiTestCase::withEnv(['DEFAULT_URI' => 'https://example.org']);
        $response = ApiTestCase::request('GET', '/healthz');
        expect($response->status)->toBe(200)
            ->and($response->headers)->not->toHaveKey('strict-transport-security');
    });

    it('extra: sends no Strict-Transport-Security while DEFAULT_URI is an http address', function (): void {
        ApiTestCase::withEnv(['DEFAULT_URI' => 'http://example.org']);
        $response = ApiTestCase::request('GET', '/healthz', ['server' => ['HTTPS' => 'on', 'SERVER_PORT' => '443']]);
        expect($response->status)->toBe(200)
            ->and($response->headers)->not->toHaveKey('strict-transport-security');
    });

    it('extra: sends no Strict-Transport-Security while DEFAULT_URI is unset', function (): void {
        ApiTestCase::withEnv(['DEFAULT_URI' => '']);
        $response = ApiTestCase::request('GET', '/healthz', ['server' => ['HTTPS' => 'on', 'SERVER_PORT' => '443']]);
        expect($response->status)->toBe(200)
            ->and($response->headers)->not->toHaveKey('strict-transport-security');
    });
});
