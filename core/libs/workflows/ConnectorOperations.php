<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\MVC\Models\Integrationconnection;

/**
 * Finds what a connector_action node names (Workflows D-015): the connection, by its name in the workflow's
 * workspace (names are unique there), and the operation, in the connector version the connection pins. Publish
 * checks a draft with it (ConnectorActionTargets) and a step resolves its call with it (ConnectorAction), so both
 * read the same connection. An inbound_webhook trigger names a connection and an event type its connector declares
 * (Workflows D-016; InboundWebhookTargets checks it at publish).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorOperations
{
    /**
     * @var ConnectorRegistry|null
     */
    private $registry;

    /**
     * @param ConnectorRegistry|null $registry The connectors Gaia ships; read from the registry file when null
     */
    public function __construct(?ConnectorRegistry $registry = null)
    {
        $this->registry = $registry;
    }

    /**
     * The live connection of this name in the workspace.
     *
     * @param  string|null $workspaceId The workflow's workspace; a workflow outside a workspace has no connections
     * @param  string      $name
     * @return array|null id, connectorKey, connectorVersion; null when there is none
     */
    public function connection(?string $workspaceId, string $name): ?array
    {
        if ($workspaceId === null || $workspaceId === '' || trim($name) === '') {
            return null;
        }
        $row = Integrationconnection::findFirst([
            'columns' => 'id, connectorKey, connectorVersion',
            'conditions' => 'workspaceId = :workspaceId: AND name = :name: AND deleted = false',
            'bind' => ['workspaceId' => $workspaceId, 'name' => trim($name)],
        ]);

        return $row ? [
            'id' => (string) $row->id,
            'connectorKey' => (string) $row->connectorKey,
            'connectorVersion' => (string) $row->connectorVersion,
        ] : null;
    }

    /**
     * The operation of the connection's connector version.
     *
     * @param  array  $connection As connection() gives it
     * @param  string $name
     * @return OperationDescriptor|null Null when the connector or the operation is not known
     */
    public function operation(array $connection, string $name): ?OperationDescriptor
    {
        try {
            return $this->registry()->operation(
                (string) $connection['connectorKey'],
                (string) $connection['connectorVersion'],
                $name
            );
        } catch (ConnectorNotFound $notFound) {
            return null;
        }
    }

    /**
     * The trigger of the connection's connector version for an event type (an inbound_webhook trigger, Workflows
     * D-016).
     *
     * @param  array  $connection As connection() gives it
     * @param  string $eventType
     * @return TriggerDescriptor|null Null when the connector is not known or does not declare the event type
     */
    public function trigger(array $connection, string $eventType): ?TriggerDescriptor
    {
        try {
            return $this->registry()->trigger(
                (string) $connection['connectorKey'],
                (string) $connection['connectorVersion'],
                $eventType
            );
        } catch (ConnectorNotFound $notFound) {
            return null;
        }
    }

    /**
     * The connector class of the connection's connector version, to preview a call with.
     *
     * @param  array $connection As connection() gives it
     * @return Connector|null Null when the connector is not known
     */
    public function connector(array $connection): ?Connector
    {
        try {
            return $this->registry()->get((string) $connection['connectorKey'], (string) $connection['connectorVersion']);
        } catch (ConnectorNotFound $notFound) {
            return null;
        }
    }

    /**
     * The connection as a connector reads it, with its status and its opened credentials, for a call that sends
     * nothing (a dry run previews with the real secrets so they are masked as a real request's are).
     *
     * @param  string $id
     * @return array|null {status, connection: ConnectorConnection}; null when there is no live connection
     * @throws \RuntimeException When the credentials cannot be opened
     */
    public function openConnection(string $id): ?array
    {
        $row = Integrationconnection::findFirst([
            'columns' => 'id, status, config, credentials',
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $id],
        ]);
        if (!$row) {
            return null;
        }
        $secrets = (new ConnectionCredentials())->open($row->credentials);

        return [
            'status' => (string) $row->status,
            'connection' => new ConnectorConnection($id, ConnectionCredentials::decode($row->config) ?? [], $secrets),
        ];
    }

    /**
     * @return ConnectorRegistry
     */
    private function registry(): ConnectorRegistry
    {
        if ($this->registry === null) {
            $this->registry = ConnectorRegistry::fromFile();
        }

        return $this->registry;
    }
}
