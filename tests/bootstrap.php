<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

// bootEnv() loads .env, .env.test for APP_ENV=test and exposes APP_DEBUG
// ("1" or "0") in $_SERVER; phpunit.xml.dist sets APP_ENV=test.
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

if (($_SERVER['APP_DEBUG'] ?? '0') === '1') {
    umask(0000);
}
