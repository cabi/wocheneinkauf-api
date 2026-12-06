<?php

declare(strict_types=1);

use App\Tests\AppTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

/*
 * Temporary harness check: proves that Pest boots the Symfony kernel, that the
 * test container is reachable and that the test database answers. The HTTP case
 * documents the current routing state (no /healthz route exists yet) and has to
 * be removed or rewritten as soon as the endpoint does.
 */

it('boots the kernel and exposes the test container', function (): void {
    AppTestCase::bootTestKernel();

    $container = AppTestCase::serviceContainer();

    expect($container)->toBeInstanceOf(TestContainer::class)
        ->and($container->has('doctrine'))->toBeTrue();
});

it('connects to the test database from DATABASE_URL', function (): void {
    AppTestCase::bootTestKernel();

    $connection = AppTestCase::serviceContainer()->get('doctrine.dbal.default_connection');
    if (! $connection instanceof Connection) {
        throw new RuntimeException('doctrine.dbal.default_connection is not a DBAL connection.');
    }

    /** @var string $database */
    $database = $connection->fetchOne('SELECT DATABASE()');
    /** @var int $one */
    $one = $connection->fetchOne('SELECT 1');

    expect($one)->toBe(1)
        ->and($database)->toBe('wocheneinkauf_test');
});

it('answers 404 for the not yet existing /healthz route', function (): void {
    $client = AppTestCase::browser();
    $client->request('GET', '/healthz');

    expect($client->getResponse()->getStatusCode())->toBe(404);
});
