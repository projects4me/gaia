<?php

use Phalcon\Di\FactoryDefault\Cli as CliDI;
use Phalcon\Cli\Console as ConsoleApp;
use Gaia\Libraries\Utils\executiontime;

define('APP_PATH', realpath('.'));
define('DS', DIRECTORY_SEPARATOR);

require APP_PATH . '/autoload.php';

// A fatal error is not a Throwable: write it to stderr and exit non-zero.
\Gaia\Exception\CliFatalErrorHandler::register();

global $logger,$timer,$loggerFactory;

// Every command starts its own trace; outbound calls (Ares, Hermes) send a child traceparent.
$traceContext = \Gaia\Libraries\Telemetry\TraceContext::start();

// Logs: JSON lines on stderr, or the old files with LOG_TARGET=file (config/logging.php).
$loggerFactory = \Gaia\Libraries\Telemetry\LoggerFactory::forApplication(APP_PATH, 'gaia-cli', $traceContext);
$logger = $loggerFactory->create('application', APP_PATH . '/logs/application.log');

$timer = new executiontime();

// Using the CLI factory default services container
$di = new CliDI();

$di->setShared(\Gaia\Libraries\Telemetry\CurrentTrace::SERVICE, $traceContext);

// Spans (a worker's job attempts, their outbound calls) go to the OTLP endpoint of config/telemetry.php, in batches
// while the process runs and the rest when it exits; off when no endpoint is set.
try {
    $tracing = \Gaia\Libraries\Telemetry\Tracing::fromSettings(
        \Gaia\Libraries\Telemetry\TracingSettings::fromFile(APP_PATH . '/config/telemetry.php'),
        'gaia-cli',
        $logger,
        true
    );
} catch (\Throwable $e) {
    // Tracing fails open: a broken telemetry config must not stop the command.
    $logger->warning('tracing disabled: ' . get_class($e));
    $tracing = \Gaia\Libraries\Telemetry\Tracing::disabled();
}
$di->setShared(\Gaia\Libraries\Telemetry\Tracing::SERVICE, $tracing);
register_shutdown_function(function () use ($tracing) {
    $tracing->shutdown();
});

$di->set('db', function () use ($loggerFactory) {
    $config = $GLOBALS['settings']['database']->toArray();
    $connection = \Gaia\Db\Factory\ConnectionFactory::create($config);
    $eventsManager = new Phalcon\Events\Manager();
    $dblogger = $loggerFactory->create('db', APP_PATH . '/logs/db.log');
    $logBindValues = $loggerFactory->logsBindValues();
    //Listen all the database events
    $eventsManager->attach('db', function($event, $connection) use ($dblogger, $logBindValues) {
        if ($event->getType() == 'beforeQuery') {
            $GLOBALS['timer']->diff();
            $sqlVariables = $connection->getSQLVariables();
            if (!empty($sqlVariables) && $logBindValues) {
                $dblogger->info(print_r($connection->getSQLBindTypes(),1) . ' ' . join(', ', $sqlVariables));
            } else {
                $dblogger->info(print_r($connection->getSQLBindTypes(),1));
            }
        }
        if ($event->getType() == 'afterQuery') {
            $dblogger->info('Query execution time:'.($GLOBALS['timer']->diff()).' seconds');
            $dblogger->info($connection->getSQLStatement());
        }
    });

    //Assign the eventsManager to the db adapter instance
    $connection->setEventsManager($eventsManager);
    return $connection;
});

$di->set(
    'metaManager',
    new \Gaia\Libraries\Meta\Manager($di)
);

$di->set(
    'metaMigration',
    new \Gaia\Libraries\Meta\Migration($di)
);

$di->set(
    'migrationDriver',
    new \Gaia\Libraries\Meta\Migration\Driver($di)
);

$di->set(
    'fileHandler',
    new \Gaia\Libraries\File\Handler($di)
);

// Load the configuration file (if any)
$di->set(
    'config',
    new \Gaia\Libraries\Config($di)
);

// Gaia's cache, built on first use from config/cache.php (a NullCache unless CACHE_ADAPTER is set)
$di->setShared('cache', function () {
    return \Gaia\Libraries\Cache\CacheFactory::fromSettings(
        $GLOBALS['settings']['cache'] ?? null,
        $GLOBALS['logger'] ?? null
    );
});

$di->set(
    'dialectFactory',
    new \Gaia\Db\Factory\DialectFactory($di, $GLOBALS['settings']['database']['adapter'])
);

$di->set(
    'dialect',
    $di->get('dialectFactory')->getDialect()
);

$di->set(
    'migrationFactory',
    new \Gaia\Db\Factory\MigrationFactory($di, $GLOBALS['settings']['database']['adapter'])
);

$di->set(
    'migrationHandler',
    $di->get('migrationFactory')->getHandler()
);

$di->set(
    'relationshipFactory',
    new \Gaia\Core\MVC\Models\Relationships\Factory\RelationshipFactory($di)
);

$di->set(
    'serviceFactory',
    new \Gaia\Services\ServiceFactory($di)
);

// Integration services (the connector registry, issued webhook secrets).
$di->register(new \Gaia\Libraries\Integrations\IntegrationsServiceProvider());

// Create a console application
$console = new ConsoleApp();

$console->setDI($di);

/**
 * Process the console arguments
 */
$arguments = [];

foreach ($argv as $k => $arg) {
    if ($k === 1) {
        $arguments['task'] = $arg;
    } elseif ($k === 2) {
        $arguments['action'] = $arg;
    } elseif ($k >= 3) {
        $arguments['params'][] = $arg;
    }
}

try {
    // Handle incoming arguments
    $console->handle($arguments);
} catch (\Throwable $throwable) {
    // Every error (Gaia's, Phalcon's or PHP's) goes to stderr with a failing
    // exit code.
    fwrite(STDERR, $throwable->getMessage() . PHP_EOL);
    exit(1);
}