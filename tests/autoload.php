<?php

$loader = new \Phalcon\Autoload\Loader();

$loader->setNamespaces(
    [
    "Gaia\\Tests\\Controller" => APP_PATH . '/tests/api/controllers',
    "Gaia\\Tests\\Controller\\Components\\Events" => APP_PATH . '/tests/api/controllers/components/events',
    "Gaia\\Tests\\Models\\Behaviors" => APP_PATH . '/tests/models/behaviors',
    "Gaia\\Tests\\Libraries\\Security" => APP_PATH . '/tests/libraries/security',
    "Gaia\\Tests\\Libraries\\Mentions" => APP_PATH . '/tests/libraries/mentions',
    "Gaia\\Tests\\Libraries\\Utils" => APP_PATH . '/tests/libraries/utils',
    "Gaia\\Tests\\Libraries\\Cache" => APP_PATH . '/tests/libraries/cache',
    "Gaia\\Tests\\Libraries\\Telemetry" => APP_PATH . '/tests/libraries/telemetry',
    "Gaia\\Tests\\Libraries\\Workflows" => APP_PATH . '/tests/libraries/workflows',
    "Gaia\\Tests\\Libraries\\Integrations" => APP_PATH . '/tests/libraries/integrations',
    "Gaia\\Tests\\Libraries\\Transform" => APP_PATH . '/tests/libraries/transform',
    "Gaia\\Tests\\Libraries\\Limits" => APP_PATH . '/tests/libraries/limits',
    "Gaia\\Tests\\Tools\\GaiaDev" => APP_PATH . '/tests/tools/gaia-dev',
    "GaiaDev" => APP_PATH . '/tools/gaia-dev/src',
    "Gaia\\Tests\\Tools\\ApiTester" => APP_PATH . '/tests/tools/api-tester',
    "ApiTester" => APP_PATH . '/tools/api-tester/src',
    "Gaia\\Tests\\Tools\\Quality" => APP_PATH . "/tests/tools/quality",
    "Quality" => APP_PATH . "/tools/quality/src",
    "Gaia\\Tests\\PHPUnit" => APP_PATH . "/tests/phpunit",
    ]
);

$loader->register();