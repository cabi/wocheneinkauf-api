<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    // A warning printed into the response can turn the response into a 200 with broken JSON.
    // PHP prints startup warnings before this code runs; they need display_errors=Off in php.ini.
    if (! (bool) ($context['APP_DEBUG'] ?? false)) {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
    }

    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
