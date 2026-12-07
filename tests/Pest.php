<?php

declare(strict_types=1);

use App\Tests\ApiTestCase;

/*
 * Bind every test folder to ApiTestCase, the harness base case. `uses()` is
 * Pest 4's way to bind a base class; ApiTestCase extends Symfony's WebTestCase
 * and exposes the protected static helpers publicly (see tests/ApiTestCase.php).
 */
uses(ApiTestCase::class)->in('Api', 'Unit', 'Store', 'Setup');
