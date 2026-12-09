<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\TerminableInterface;

/*
 * PHP only, no pytest twin: the first deployment answered 500 on every path,
 * because the database password contained characters that DATABASE_URL encodes
 * as "%XX", and the container read "%XX...%XX" as the name of a parameter.
 */

describe('DATABASE_URL', function (): void {
    it('extra: a percent-encoded password in DATABASE_URL reaches the database', function (): void {
        ApiTestCase::withEnv(['DATABASE_URL' => DatabaseUrlTestHelpers::withEncodedPassword()]);

        $response = ApiTestCase::request('GET', '/healthz');

        expect($response->status)->toBe(200)
            ->and($response->json)->toBe(['ok' => true]);
    });

    it('extra: a database that does not answer leaves /healthz up and the terminate phase quiet', function (): void {
        ApiTestCase::withEnv(['DATABASE_URL' => 'mysql://nobody:none@127.0.0.1:1/none?serverVersion=10.11.19-MariaDB&charset=utf8mb4']);
        $kernel = ApiTestCase::bootTestKernel();
        if (! $kernel instanceof TerminableInterface) {
            throw new RuntimeException('The test kernel cannot terminate a request.');
        }

        $request = Request::create('/healthz');
        $response = $kernel->handle($request);

        // The terminate listener asks the schema here; a database that is down
        // gets no cleanup and throws nothing (the first deployment appended a
        // second error body and an error page to every response).
        $kernel->terminate($request, $response);

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toBe('{"ok":true}');
    });
});

/** @internal */
final class DatabaseUrlTestHelpers
{
    /**
     * The database URL of the test environment with every character of the
     * password written as "%XX", the way a password with special characters
     * has to be written. Two encoded characters at least: the container only
     * mistook "%XX...%XX" for a parameter reference, never a single one.
     */
    public static function withEncodedPassword(): string
    {
        $url = $_ENV['DATABASE_URL'] ?? null;
        if (! is_string($url) || preg_match('{^(?<head>mysql://[^:@/]+:)(?<password>[^@]*)(?<tail>@.*)$}', $url, $match) !== 1) {
            throw new RuntimeException('DATABASE_URL of the test environment is not a MySQL URL with a password.');
        }

        $encoded = implode('', array_map(
            static fn (string $character): string => '%'.strtoupper(dechex(\ord($character))),
            str_split($match['password']),
        ));

        return $match['head'].$encoded.$match['tail'];
    }
}
