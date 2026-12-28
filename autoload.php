<?php

/**
 * This file is used to load some of the basic files required by the
 * application and at the same time the file also sets up the auto-loading
 * for the application that follows a certain pattern
 *
 * The assets to be loaded are:
 *
 * * Core Controllers & components.
 * * Core Models and Behaviors.
 * * Core Libraries.
 * * Core Config
 * * Application Controllers.
 * * Application Models.
 * * Application Routes
 * * Application Config
 * * Custom Controllers
 * * Custom Models
 * * Custom Routes
 */

require APP_PATH . '/vendor/autoload.php';

require_once APP_PATH . '/core/libs/file/handler.php';

require_once APP_PATH . '/core/libs/meta/ModelMetadataSource.php';
require_once APP_PATH . '/core/libs/meta/PermissionMap.php';
require_once APP_PATH . '/core/libs/meta/ServiceRules.php';
require_once APP_PATH . '/core/libs/meta/ServiceCreate.php';
require_once APP_PATH . '/core/libs/meta/FileModelMetadataSource.php';
require_once APP_PATH . '/core/libs/meta/CachedModelMetadataSource.php';
require_once APP_PATH . '/core/libs/meta/ModelMetadataSourceFactory.php';
require_once APP_PATH . '/core/libs/meta/manager.php';
require_once APP_PATH . '/core/libs/meta/ViewSettings.php';
require_once APP_PATH . '/core/libs/meta/ViewSql.php';
require_once APP_PATH . '/core/libs/meta/migration.php';
require_once APP_PATH . '/core/libs/meta/migration/plan.php';
require_once(APP_PATH . '/core/libs/meta/migration/driver.php');

require_once APP_PATH . '/core/libs/config.php';

require_once APP_PATH . '/core/libs/utils/executiontime.php';
require_once APP_PATH . '/core/libs/utils/ServerTiming.php';
require_once APP_PATH . '/core/libs/utils/ServerTimingRecorder.php';
require_once(APP_PATH . '/core/libs/utils/utility_functions.php');
require_once APP_PATH . '/core/libs/utils/Util.php';

require_once(APP_PATH . '/core/libs/oauth2.0/storage/pdo.php');

$request = new \Phalcon\Http\Request();
$appVersions = include(APP_PATH . '/version.php');
$apiVersion = $appVersions['apiVersion'];
// if api version is available in the request then load it
/**
 * @todo add more validation
 * @todo move over to config
 */
if (preg_match('@api/?(v[^/]+)@', $request->getURI(), $matches)) {
    $apiVersion = $matches[1];
}

//Register an autoloader
$loader = new \Phalcon\Autoload\Loader();

$loader->setNamespaces(
    [
        "Gaia\\MVC\\REST\\Controllers" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/',
        "Gaia\\MVC\\REST\\Controllers\\Common" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/common/',
        "Gaia\\MVC\\REST\\Controllers\\Components" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Collab" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/collab/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Docs" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/docs/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Schedules" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/schedules/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Events" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/events/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Events\\Support" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/events/support/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Notifications\\Config" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/notifications/config/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Notifications\\Modules" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/notifications/modules/',
        "Gaia\\MVC\\REST\\Controllers\\Components\\Notifications\\Services" => APP_PATH . '/app/api/' . $apiVersion . '/controllers/components/notifications/services/',
        "Gaia\\MVC\\Models\\Behaviors" => APP_PATH . '/core/mvc/models/behaviors/',
        "Gaia\\MVC\\Models" => APP_PATH . '/app/models/',
        "Gaia\\Db\\Factory" => APP_PATH . '/core/mvc/db/factory/',
        "Gaia\\Db\\Dialect" => APP_PATH . '/core/mvc/db/dialect/',
        "Gaia\\Db\\Migration" => APP_PATH . '/core/mvc/db/migration/',
        "Gaia\\Core\\MVC\\Models" => APP_PATH . '/core/mvc/models/',
        "Gaia\\Core\\MVC\\Models\\Relationships" => APP_PATH . '/core/mvc/models/relationships',
        "Gaia\\Core\\MVC\\REST\\Controllers" => APP_PATH . '/core/mvc/controllers/',
        "Gaia\\Core\\MVC\\Models\\Relationships\\Factory" => APP_PATH . '/core/mvc/models/relationships/factory',
        "Gaia\\Core\\MVC\\Models\\Query" => APP_PATH . '/core/mvc/models/query/',
        "Gaia\\Core\\MVC\\Models\\Query" => APP_PATH . '/core/mvc/models/query/',
        "Gaia\\Libraries\\Authorization" => APP_PATH . '/core/libs/authorization/',
        "Gaia\\Libraries\\Security" => APP_PATH . '/core/libs/security/',
        "Gaia\\Core\\MVC\\Http" => APP_PATH . '/core/mvc/http/',
        "Gaia\\Libraries\\Agents" => APP_PATH . '/core/libs/agents/',
        "Gaia\\Libraries\\Agents\\Blocks" => APP_PATH . '/core/libs/agents/blocks/',
        "Gaia\\Libraries\\Tools" => APP_PATH . '/core/libs/tools/',
        "Gaia\\Libraries\\Workflows" => APP_PATH . '/core/libs/workflows/',
        "Gaia\\Libraries\\Workspaces" => APP_PATH . '/core/libs/workspaces/',
        "Gaia\\Libraries\\Conversations" => APP_PATH . '/core/libs/conversations/',
        "Gaia\\Libraries\\Events" => APP_PATH . '/core/libs/events/',
        "Gaia\\Libraries\\Mentions" => APP_PATH . '/core/libs/mentions/',
        "Gaia\\Libraries\\Issues" => APP_PATH . '/core/libs/issues/',
        "Gaia\\Libraries\\Tags" => APP_PATH . '/core/libs/tags/',
        "Gaia\\Libraries\\Schedules" => APP_PATH . '/core/libs/schedules/',
        "Gaia\\Libraries\\Runtime" => APP_PATH . '/core/libs/runtime/',
        "Gaia\\Libraries\\Clock" => APP_PATH . '/core/libs/clock/',
        "Gaia\\Libraries\\Transform" => APP_PATH . '/core/libs/transform/',
        "Gaia\\Libraries\\Transform\\Functions" => APP_PATH . '/core/libs/transform/functions/',
        "Gaia\\Libraries\\Integrations" => APP_PATH . '/core/libs/integrations/',
        "Gaia\\Libraries\\Serviceusers" => APP_PATH . '/core/libs/serviceusers/',
        "Gaia\\Libraries\\AgentMemory" => APP_PATH . '/core/libs/agentmemory/',
        "Gaia\\Libraries\\Runtime\\Handlers" => APP_PATH . '/core/libs/runtime/handlers/',
        "Gaia\\Libraries\\Capacity" => APP_PATH . '/core/libs/capacity/',
        "Gaia\\Libraries\\Retention" => APP_PATH . '/core/libs/retention/',
        "Gaia\\Libraries\\Limits" => APP_PATH . '/core/libs/limits/',
        "Gaia\\Libraries\\Capacity" => APP_PATH . '/core/libs/capacity/',
        "Gaia\\Libraries\\Docs" => APP_PATH . '/core/libs/docs/',
        "Gaia\\Libraries\\Workspaces" => APP_PATH . '/core/libs/workspaces/',
        "Gaia\\Exception" => APP_PATH . '/core/exceptions/',
        "Gaia\\Events\\Notification" => APP_PATH . '/core/events/notifications/',
        "Gaia\\Events" => APP_PATH . '/core/events/',
        "Gaia\\Templates\\Email" => APP_PATH . '/app/templates/email/',
        "Gaia\\Workflows\\Process" => APP_PATH . '/app/workflows/process/',
        "Gaia\\Workflows\\Actions" => APP_PATH . '/core/workflows/actions/',
        "Gaia\\Libraries\\Utils" => APP_PATH . '/core/libs/utils/',
        "Gaia\\Libraries\\Search" => APP_PATH . '/core/libs/search/',
        "Gaia\\Libraries\\Cache" => APP_PATH . '/core/libs/cache/',
        "Gaia\\Libraries\\Telemetry" => APP_PATH . '/core/libs/telemetry/',
        "Gaia\\Libraries\\Integrations\\Http" => APP_PATH . '/core/libs/integrations/http/',
        "Gaia\\Libraries\\Integrations\\Webhooks" => APP_PATH . '/core/libs/integrations/webhooks/',
        "Gaia\\Libraries\\Integrations\\Connectors\\GitHub" => APP_PATH . '/core/libs/integrations/connectors/github/',
        "Gaia\\Libraries\\Integrations\\Connectors\\Jira" => APP_PATH . '/core/libs/integrations/connectors/jira/',
        "Gaia\\Libraries\\Integrations\\Connectors\\Asana" => APP_PATH . '/core/libs/integrations/connectors/asana/',
        "Gaia\\Libraries\\Integrations\\Connectors\\Monday" => APP_PATH . '/core/libs/integrations/connectors/monday/',
        "Gaia\\Libraries\\Integrations\\Connectors\\Redmine" => APP_PATH . '/core/libs/integrations/connectors/redmine/',
        "Gaia\\Libraries\\Integrations\\Connectors\\Trello" => APP_PATH . '/core/libs/integrations/connectors/trello/',
        "Gaia\\Libraries\\Integrations\\Jobs" => APP_PATH . '/core/libs/integrations/jobs/',
        "Gaia\\Libraries\\Integrations\\Execution" => APP_PATH . '/core/libs/integrations/execution/',
        "Gaia\\Libraries\\Integrations\\Links" => APP_PATH . '/core/libs/integrations/links/',
        "Gaia\\Services" => APP_PATH . '/core/services/',
    ]
);

$loader->setClasses(
    [
        'Gaia\\MVC\\Router' => APP_PATH . '/core/mvc/router.php',
        // Loaded on use (migrate --dry-run): it implements Phalcon 4's AdapterInterface, which doesn't compile
        // on Phalcon 5, and must not stop Gaia from booting there.
        'Gaia\\Libraries\\Meta\\Migration\\PlanningConnection' => APP_PATH . '/core/libs/meta/migration/planningconnection.php',
    ]
);

$loader->setDirectories(
    [
        __DIR__ . '/core/tasks',
    ]
);

$loader->register();
