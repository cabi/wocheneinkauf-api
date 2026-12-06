<?php

declare(strict_types=1);

use App\Tests\AppTestCase;

/*
 * Pest binds every test in tests/Feature to AppTestCase, which extends Symfony's
 * WebTestCase. Symfony 8.2 has no reusable KernelTestTrait/WebTestTrait yet, so
 * the PHPUnit base class is the supported entry point; AppTestCase only exposes
 * the protected static helpers publicly so PHPStan can analyse the closures.
 *
 * Functional API tests go to tests/Api and bind API Platform's test case there:
 *     pest()->extend(ApiPlatform\Test\ApiTestCase::class);
 * ApiPlatform\Test\ApiTestCase lives in api-platform/core (the separate
 * api-platform/test package is a Composer "replace" target since 5.0) and
 * extends KernelTestCase. It needs its own directory because Pest refuses to
 * bind two test cases to the same folder.
 */
pest()->extend(AppTestCase::class)->in('Feature');
