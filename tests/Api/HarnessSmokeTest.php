<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use Symfony\Component\Clock\Clock;

/*
 * Harness smoke checks: proves the schema is applied, the test database is the
 * right one, the per-test reset gives deterministic ids, the HTTP client works,
 * env overrides are visible and the clock can be mocked through the container.
 */

it('applies the schema and connects to the test database', function (): void {
    $connection = ApiTestCase::secondConnection();

    $tables = $connection->fetchFirstColumn(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('lists', 'photos', 'items', 'item_transfers', 'bundles', 'rate_buckets')
         ORDER BY TABLE_NAME",
    );

    expect($tables)->toBe(['bundles', 'items', 'item_transfers', 'lists', 'photos', 'rate_buckets'])
        ->and($connection->fetchOne('SELECT DATABASE()'))->toBe('wocheneinkauf_test');
});

it('resets tables so ids restart at 1', function (): void {
    $connection = ApiTestCase::secondConnection();
    $connection->executeStatement(
        "INSERT INTO lists (key_hash, name, revision, created_at, last_access_at) VALUES ('k', 'Test', 0, 0, 0)",
    );

    expect($connection->fetchOne('SELECT id FROM lists'))->toBe(1);
});

it('answers 404 for the not yet existing /healthz route', function (): void {
    $response = ApiTestCase::request('GET', '/healthz');

    ApiTestCase::assertStatusCode($response, 404);
});

it('exposes env overrides to the next kernel boot', function (): void {
    ApiTestCase::withEnv(['WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS' => '7']);

    expect($_ENV['WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS'] ?? null)->toBe('7')
        ->and($_SERVER['WOCHENEINKAUF_MAX_PERSISTENT_PHOTOS'] ?? null)->toBe('7');
});

it('boots the kernel and shows the mocked time', function (): void {
    ApiTestCase::mockTime('2022-01-01 12:00:00');
    ApiTestCase::bootTestKernel();

    expect(ApiTestCase::serviceContainer()->has('doctrine'))->toBeTrue()
        ->and(Clock::get()->now()->format('Y-m-d H:i:s'))->toBe('2022-01-01 12:00:00');
});
