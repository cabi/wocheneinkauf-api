<?php
declare(strict_types=1);

use App\Http\ProxyHintListener;
use App\Tests\ApiTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Request;

/**
 * PHP only, no pytest twin: the hint for an empty TRUSTED_PROXIES.
 *
 * The kernel runs without debug mode here, as the hint is muted in debug mode.
 * The warning is logged once per PHP process, so every test resets the flag.
 */
final class ProxyHintTestHelpers
{
    private const PREFIX = 'TRUSTED_PROXIES is empty';

    /**
     * The hint records of Monolog's main handler, a TestHandler in the test
     * environment (config/packages/monolog.yaml). The test client reboots the
     * kernel before a further request, so the handler holds the records of the
     * last request only. A debug kernel also logs the matched route and the
     * database connection there, which is no hint.
     *
     * The lookup goes through a callable and a parameter of type object, as
     * tests/Api/SetupEndpointTest.php does it: the Symfony rules of PHPStan read
     * the dev container, where the service is private and a StreamHandler.
     *
     * @return list<LogRecord>
     */
    public static function hints(): array
    {
        $get = ApiTestCase::serviceContainer()->get(...);

        return self::hintsWithin($get('monolog.handler.main'));
    }

    /**
     * @return list<LogRecord>
     */
    private static function hintsWithin(object $handler): array
    {
        if (!$handler instanceof TestHandler) {
            Assert::fail(sprintf('monolog.handler.main is %s, expected %s (config/packages/monolog.yaml, when@test).', get_debug_type($handler), TestHandler::class));
        }

        return array_values(array_filter(
            $handler->getRecords(),
            static fn (LogRecord $record): bool => str_starts_with($record->message, self::PREFIX),
        ));
    }
}

describe('proxy hint', function (): void {
    beforeEach(function (): void {
        (new ReflectionProperty(ProxyHintListener::class, 'warned'))->setValue(null, false);
    });

    afterEach(function (): void {
        // Kernel::boot sets the static list only for a non-empty TRUSTED_PROXIES, so a trusted proxy would leak into the next test.
        Request::setTrustedProxies([], 0);
    });

    it('extra: warns once when PHP is reached from a private address and no proxy is trusted', function (): void {
        ApiTestCase::browserWithoutDebug();

        $public = ApiTestCase::request('GET', '/healthz', ['server' => ['REMOTE_ADDR' => '203.0.113.5']]);
        expect($public->status)->toBe(200)
            ->and(ProxyHintTestHelpers::hints())->toBe([]);

        // The test client reboots the kernel before a further request, so the
        // handler holds the records of the last request only.
        $private = ApiTestCase::request('GET', '/healthz', ['server' => ['REMOTE_ADDR' => '10.0.0.1']]);
        $hints = ProxyHintTestHelpers::hints();
        Assert::assertSame(200, $private->status);
        Assert::assertCount(1, $hints);
        Assert::assertSame(Level::Warning, $hints[0]->level);
        Assert::assertSame(
            'TRUSTED_PROXIES is empty, but PHP was reached from the private address 10.0.0.1: unless PHP sees the clients directly, all visitors share one rate-limit bucket (docs/08-deployment.md, section 1)',
            $hints[0]->message,
        );
        Assert::assertSame(['ip' => '10.0.0.1'], $hints[0]->context);

        $again = ApiTestCase::request('GET', '/healthz', ['server' => ['REMOTE_ADDR' => '192.168.1.4']]);

        expect($again->status)->toBe(200)
            ->and(ProxyHintTestHelpers::hints())->toBe([]);
    });

    it('extra: stays silent when the proxy is trusted', function (): void {
        ApiTestCase::withEnv(['TRUSTED_PROXIES' => '10.0.0.1']);
        ApiTestCase::browserWithoutDebug();

        $response = ApiTestCase::request('GET', '/healthz', [
            'headers' => ['X-Forwarded-For' => '203.0.113.5'],
            'server' => ['REMOTE_ADDR' => '10.0.0.1'],
        ]);

        expect($response->status)->toBe(200)
            ->and(ProxyHintTestHelpers::hints())->toBe([]);
    });

    it('extra: stays silent in debug mode', function (): void {
        $response = ApiTestCase::request('GET', '/healthz', ['server' => ['REMOTE_ADDR' => '10.0.0.1']]);

        expect($response->status)->toBe(200)
            ->and(ProxyHintTestHelpers::hints())->toBe([]);
    });
});
