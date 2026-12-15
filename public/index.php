<?php

use Phalcon\DI\FactoryDefault;
use Gaia\Libraries\Utils\BindValueFormatter;
use Gaia\Libraries\Utils\executiontime;
use Phalcon\Events\Event;
use Phalcon\Events\Manager as EventsManager;

/**
 * Error Reporting
 *
 * @todo Remove before publishing
 */
// docker/php/conf.d/diagnostics.ini (gaia-test services) sets gaia.diagnostics=1: keep its
// E_ALL and log-only settings so deprecations and warnings reach the PHP log.
if (!get_cfg_var('gaia.diagnostics')) {
    error_reporting(E_ERROR);
    ini_set('display_errors', true);
}

// Setup the application constants
define('APP_PATH', realpath('..'));
define('DS', DIRECTORY_SEPARATOR);

require APP_PATH . '/autoload.php';

// A fatal error is not a Throwable: log it and answer a JSON 500 instead of an empty 200.
\Gaia\Exception\FatalErrorHandler::register();

/**
 * @todo Need a more appropriate place for this
 */

// The request's W3C trace context: continue the caller's traceparent or start a new trace.
// Its trace id is the correlation id, sent on every response (errors and preflights included).
$traceContext = \Gaia\Libraries\Telemetry\TraceContext::fromTraceparent($_SERVER['HTTP_TRACEPARENT'] ?? null);
header('X-Correlation-Id: ' . $traceContext->correlationId());

// Logs: JSON lines on the container log, or the old files with LOG_TARGET=file (config/logging.php).
global $logger, $loggerFactory;
$loggerFactory = \Gaia\Libraries\Telemetry\LoggerFactory::forApplication(APP_PATH, 'gaia-web', $traceContext);
$logger = $loggerFactory->create('application', APP_PATH . '/logs/application.log');

// Allow from any origin
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
    header('Access-Control-Allow-Headers: Accept, Accept-CH, Accept-Charset, Accept-Datetime, Accept-Encoding, Accept-Ext, Accept-Features, Accept-Language, Accept-Params, Accept-Ranges, Access-Control-Allow-Credentials, Access-Control-Allow-Headers, Access-Control-Allow-Methods, Access-Control-Allow-Origin, Access-Control-Expose-Headers, Access-Control-Max-Age, Access-Control-Request-Headers, Access-Control-Request-Method, Age, Allow, Alternates, Authentication-Info, Authorization, C-Ext, C-Man, C-Opt, C-PEP, C-PEP-Info, CONNECT, Cache-Control, Compliance, Connection, Content-Base, Content-Disposition, Content-Encoding, Content-ID, Content-Language, Content-Length, Content-Location, Content-MD5, Content-Range, Content-Script-Type, Content-Security-Policy, Content-Style-Type, Content-Transfer-Encoding, Content-Type, Content-Version, Cookie, Cost, DAV, DELETE, DNT, DPR, Date, Default-Style, Delta-Base, Depth, Derived-From, Destination, Differential-ID, Digest, ETag, Expect, Expires, Ext, From, GET, GetProfile, HEAD, HTTP-date, Host, IM, If, If-Match, If-Modified-Since, If-None-Match, If-Range, If-Unmodified-Since, Keep-Alive, Label, Last-Event-ID, Last-Modified, Link, Location, Lock-Token, MIME-Version, Man, Max-Forwards, Media-Range, Message-ID, Meter, Negotiate, Non-Compliance, OPTION, OPTIONS, OWS, Opt, Optional, Ordering-Type, Origin, Overwrite, P3P, PEP, PICS-Label, POST, PUT, Pep-Info, Permanent, Position, Pragma, ProfileObject, Protocol, Protocol-Query, Protocol-Request, Proxy-Authenticate, Proxy-Authentication-Info, Proxy-Authorization, Proxy-Features, Proxy-Instruction, Public, RWS, Range, Referer, Refresh, Resolution-Hint, Resolver-Location, Retry-After, Safe, Sec-Websocket-Extensions, Sec-Websocket-Key, Sec-Websocket-Origin, Sec-Websocket-Protocol, Sec-Websocket-Version, Security-Scheme, Server, Set-Cookie, Set-Cookie2, SetProfile, SoapAction, Status, Status-URI, Strict-Transport-Security, SubOK, Subst, Surrogate-Capability, Surrogate-Control, TCN, TE, TRACE, Timeout, Title, Trailer, Transfer-Encoding, UA-Color, UA-Media, UA-Pixels, UA-Resolution, UA-Windowpixels, URI, Upgrade, User-Agent, Variant-Vary, Vary, Version, Via, Viewport-Width, WWW-Authenticate, Want-Digest, Warning, Width, X-Content-Duration, X-Content-Security-Policy, X-Content-Type-Options, X-CustomHeader, X-DNSPrefetch-Control, X-Forwarded-For, X-Forwarded-Port, X-Forwarded-Proto, X-Frame-Options, X-Modified, X-OTHER, X-PING, X-PINGOTHER, X-Powered-By, X-Requested-With, traceparent, tracestate'); // cache for 1 day
    header('Access-Control-Expose-Headers: Accept, Accept-CH, Accept-Charset, Accept-Datetime, Accept-Encoding, Accept-Ext, Accept-Features, Accept-Language, Accept-Params, Accept-Ranges, Access-Control-Allow-Credentials, Access-Control-Allow-Headers, Access-Control-Allow-Methods, Access-Control-Allow-Origin, Access-Control-Expose-Headers, Access-Control-Max-Age, Access-Control-Request-Headers, Access-Control-Request-Method, Age, Allow, Alternates, Authentication-Info, Authorization, C-Ext, C-Man, C-Opt, C-PEP, C-PEP-Info, CONNECT, Cache-Control, Compliance, Connection, Content-Base, Content-Disposition, Content-Encoding, Content-ID, Content-Language, Content-Length, Content-Location, Content-MD5, Content-Range, Content-Script-Type, Content-Security-Policy, Content-Style-Type, Content-Transfer-Encoding, Content-Type, Content-Version, Cookie, Cost, DAV, DELETE, DNT, DPR, Date, Default-Style, Delta-Base, Depth, Derived-From, Destination, Differential-ID, Digest, ETag, Expect, Expires, Ext, From, GET, GetProfile, HEAD, HTTP-date, Host, IM, If, If-Match, If-Modified-Since, If-None-Match, If-Range, If-Unmodified-Since, Keep-Alive, Label, Last-Event-ID, Last-Modified, Link, Location, Lock-Token, MIME-Version, Man, Max-Forwards, Media-Range, Message-ID, Meter, Negotiate, Non-Compliance, OPTION, OPTIONS, OWS, Opt, Optional, Ordering-Type, Origin, Overwrite, P3P, PEP, PICS-Label, POST, PUT, Pep-Info, Permanent, Position, Pragma, ProfileObject, Protocol, Protocol-Query, Protocol-Request, Proxy-Authenticate, Proxy-Authentication-Info, Proxy-Authorization, Proxy-Features, Proxy-Instruction, Public, RWS, Range, Referer, Refresh, Resolution-Hint, Resolver-Location, Retry-After, Safe, Sec-Websocket-Extensions, Sec-Websocket-Key, Sec-Websocket-Origin, Sec-Websocket-Protocol, Sec-Websocket-Version, Security-Scheme, Server, Set-Cookie, Set-Cookie2, SetProfile, SoapAction, Status, Status-URI, Strict-Transport-Security, SubOK, Subst, Surrogate-Capability, Surrogate-Control, TCN, TE, TRACE, Timeout, Title, Trailer, Transfer-Encoding, UA-Color, UA-Media, UA-Pixels, UA-Resolution, UA-Windowpixels, URI, Upgrade, User-Agent, Variant-Vary, Vary, Version, Via, Viewport-Width, WWW-Authenticate, Want-Digest, Warning, Width, X-Content-Duration, X-Content-Security-Policy, X-Content-Type-Options, X-CustomHeader, X-DNSPrefetch-Control, X-Forwarded-For, X-Forwarded-Port, X-Forwarded-Proto, X-Frame-Options, X-Modified, X-OTHER, X-PING, X-PINGOTHER, X-Powered-By, X-Requested-With, X-Correlation-Id'); // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        header("Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS, DELETE");
    }

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }

    exit(0);
}


try {

    global $stime, $di, $apiVersion, $logger, $timer;
    $stime = explode(" ", microtime());
    $stime = $stime[1] + $stime[0];

    // One http.request line per call, written when the response has been sent.
    $requestLog = new \Gaia\Libraries\Telemetry\RequestLogRecorder($logger, (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $stime));
    $requestLog->register((string) $_SERVER['REQUEST_METHOD'], function () use (&$di) {
        $route = isset($di) && $di->has('router') ? $di->getShared('router')->getMatchedRoute() : null;
        return $route === null ? null : $route->getPattern();
    });

    // The request's server span: ended and exported (config/telemetry.php) after the response has gone out.
    try {
        $tracing = \Gaia\Libraries\Telemetry\Tracing::fromSettings(
            \Gaia\Libraries\Telemetry\TracingSettings::fromFile(APP_PATH . '/config/telemetry.php'),
            'gaia-web',
            $logger
        );
    } catch (\Throwable $e) {
        // Tracing fails open: a broken telemetry config must not fail the request.
        $logger->warning('tracing disabled: ' . get_class($e));
        $tracing = \Gaia\Libraries\Telemetry\Tracing::disabled();
    }
    $requestSpan = new \Gaia\Libraries\Telemetry\RequestSpan(
        $tracing,
        $traceContext,
        (string) $_SERVER['REQUEST_METHOD'],
        (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $stime)
    );
    $requestSpan->register(function () use (&$di) {
        $route = isset($di) && $di->has('router') ? $di->getShared('router')->getMatchedRoute() : null;
        return $route === null ? null : $route->getPattern();
    });

    $timer = new executiontime();

    //Create a DI
    $di = new FactoryDefault();

    // Registered first, so an error anywhere later can put the correlation id in its body
    // and outbound calls (Ares, Hermes) can send a child traceparent, recorded as client spans.
    $di->setShared(\Gaia\Libraries\Telemetry\CurrentTrace::SERVICE, $traceContext);
    $di->setShared(\Gaia\Libraries\Telemetry\Tracing::SERVICE, $tracing);

    //Setup the view component
    $di->set(
        'view', function () {
            $view = new \Phalcon\Mvc\View();
            $view->setViewsDir(APP_PATH . '/app/views/');
            $view->registerEngines(
                array(
                ".volt" => 'Phalcon\Mvc\View\Engine\Volt'
                )
            );
            return $view;
        }
    );

    //Setup a base URI so that all generated URIs include the "tutorial" folder
    $di->set(
        'url', function () {
            $url = new \Phalcon\Mvc\Url();
            $url->setBaseUri('/');
            return $url;
        }
    );

    // @todo - set in di
    // @todo - add actions route
    $di->set(
        'router', function () {
            $router = new Gaia\MVC\Router();
            $router->init();
            return $router;
        }
    );


    $createDbConnection = function () use ($loggerFactory) {
        $config = $GLOBALS['settings']['database']->toArray();
        $connection = \Gaia\Db\Factory\ConnectionFactory::create($config);
        $eventsManager = new Phalcon\Events\Manager();
        $dblogger      = $loggerFactory->create('db', APP_PATH . '/logs/db.log');
        $logBindValues = $loggerFactory->logsBindValues();

        $eventsManager->attach(
            'db',
            function ($event, $connection) use ($dblogger, $logBindValues) {
                if ($event->getType() == 'beforeQuery') {
                    $GLOBALS['timer']->diff();
                    if (isset($GLOBALS['serverTiming'])) {
                        $GLOBALS['serverTiming']->beforeQuery();
                    }
                    $sqlVariables = $connection->getSQLVariables();
                    if (isset($sqlVariables) && $logBindValues) {
                        $dblogger->debug(print_r($connection->getSQLBindTypes(), 1) . ' ' . BindValueFormatter::join($sqlVariables));
                    } else {
                        $dblogger->debug(print_r($connection->getSQLBindTypes(), 1));
                    }
                }
                if ($event->getType() == 'afterQuery') {
                    if (isset($GLOBALS['serverTiming'])) {
                        $GLOBALS['serverTiming']->afterQuery($connection->getSQLStatement());
                    }
                    $dblogger->debug('Query execution time:' . ($GLOBALS['timer']->diff()) . ' seconds');
                    $dblogger->debug($connection->getSQLStatement());
                }
            }
        );

        $connection->setEventsManager($eventsManager);
        return $connection;
    };

    $di->setShared('db', function () use ($createDbConnection) {
        return $createDbConnection();
    });

    $di->set('dbUnbuffered', function () use ($createDbConnection) {
        return $createDbConnection();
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

    $di->set(
        'config',
        new \Gaia\Libraries\Config($di)
    );

    // Server-Timing breakdown, only when SERVER_TIMING=1 (see config/servertiming.php)
    if (($GLOBALS['settings']['servertiming']['enabled'] ?? false) === true) {
        $serverTiming = new \Gaia\Libraries\Utils\ServerTimingRecorder(
            $stime,
            (string) ($GLOBALS['settings']['servertiming']['allowOrigin'] ?? '')
        );
        $serverTiming->registerHeaders();
        $GLOBALS['serverTiming'] = $serverTiming;
    }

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

    // Attach all events in event manager.
    $gaiaEventManager = new \Gaia\Events\EventManager();
    $gaiaEventManager->attachEvents();

    /**
     * @todo move the migration away to elsewhere
     */
    // $di->get('migrationDriver')->migrate();

    if (isset($serverTiming)) {
        $serverTiming->markBooted();
    }

    //Handle the request
    $app = new \Phalcon\Mvc\Application($di);
    echo $app->handle($_SERVER["REQUEST_URI"])->getContent();
} catch (\Gaia\Exception\InvalidGrant $e) {
    return $e->handle();
} catch (\Gaia\Exception\Access $e) {
    return $e->handle();
} catch (\Gaia\Exception\ResourceNotFound $e) {
    return $e->handle();
} catch (\Gaia\Exception\FileNotFound $e) {
    return $e->handle();
} catch (\Gaia\Exception\MigrationDriver $e) {
    return $e->handle();
} catch (\Gaia\Exception\Permission $e) {
    return $e->handle();
} catch (\Gaia\Exception\UnAuthorized $e) {
    return $e->handle();
} catch (\Gaia\Exception\ResourceLocked $e) {
    return $e->handle();
} catch (\Gaia\Exception\Conflict $e) {
    return $e->handle();
} catch (\Gaia\Exception\BadRequest $e) {
    return $e->handle();
} catch (\Gaia\Exception\TooManyRequests $e) {
    return $e->handle();
} catch (\Gaia\Exception\PayloadTooLarge $e) {
    return $e->handle();
} catch (\Gaia\Exception\Exception $e) {
    return $e->handle();
} catch (\Throwable $e) {
    // Anything else: Phalcon's own exceptions, Gaia's InternalError
    // and PHP errors still answer in JSON.
    if (isset($requestSpan)) {
        $requestSpan->recordError($e);
    }
    $debug = ($GLOBALS['settings']['application']['debug'] ?? false) === true;
    $error = new \Gaia\Exception\PhalconError($e, $debug);
    if (isset($logger)) {
        if ($error->isNotFound()) {
            $logger->notice(get_class($e) . ': ' . $e->getMessage());
        } else {
            $logger->error(get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        }
    }
    return $error->handle();
}
