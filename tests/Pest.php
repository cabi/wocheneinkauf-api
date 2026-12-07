<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;
use App\Tests\E2E\E2ETestCase;

/*
 * Bind every test folder to its base case, the harness. `uses()` is Pest 4's
 * way to bind a base class; ApiTestCase extends Symfony's WebTestCase and
 * exposes the protected static helpers publicly (see tests/ApiTestCase.php).
 * tests/E2E runs against a running server and is bound to E2ETestCase.
 */
uses(ApiTestCase::class)->in('Api', 'Unit', 'Store', 'Setup');
uses(E2ETestCase::class)->in('E2E')->group('e2e');
