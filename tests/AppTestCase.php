<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Base class for the Pest tests.
 *
 * Symfony 8.2 ships no reusable KernelTestTrait/WebTestTrait yet (its
 * framework-bundle Test/ directory only contains *AssertionsTrait,
 * KernelTestCase and WebTestCase), so Pest binds its test closures to this
 * WebTestCase subclass (see tests/Pest.php).
 *
 * PHPStan cannot see that binding: `$this`/`static::` inside a closure at file
 * scope have no class. The wrappers below are the supported escape hatch — tests
 * call them by class name and stay analysable at level 10 without a baseline.
 * Helper names must not start with `test`: PHPUnit collects any public method
 * with that prefix as a test method, and Pest then fails looking up a closure
 * for it.
 */
abstract class AppTestCase extends WebTestCase
{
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
        return self::createClient();
    }
}
