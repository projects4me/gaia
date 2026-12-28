<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The connector registry (Integrations D-001): the connectors Gaia ships, keyed by connector key, then by version, to
 * the class implementing Gaia\Libraries\Integrations\Connector. ConnectorRegistry reads it. A connection pins a
 * version, so a new version of a connector is added next to the old one, which stays until no connection uses it.
 *
 * A connector's class lives under Gaia\Libraries\Integrations\Connectors\<Name>, with its own autoload namespace.
 */

return [
    'asana' => [
        '1' => \Gaia\Libraries\Integrations\Connectors\Asana\AsanaConnector::class,
    ],
    'github' => [
        '1' => \Gaia\Libraries\Integrations\Connectors\GitHub\GitHubConnector::class,
    ],
    'jira' => [
        '1' => \Gaia\Libraries\Integrations\Connectors\Jira\JiraConnector::class,
    ],
    'monday' => [
        '1' => \Gaia\Libraries\Integrations\Connectors\Monday\MondayConnector::class,
    ],
    'redmine' => [
        '1' => \Gaia\Libraries\Integrations\Connectors\Redmine\RedmineConnector::class,
    ],
    'trello' => [
        '1' => \Gaia\Libraries\Integrations\Connectors\Trello\TrelloConnector::class,
    ],
];
