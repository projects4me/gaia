<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;

/**
 * The connection a webhook delivery is addressed to, once its hook secret checked out (WebhookTargets::target): the
 * connection's id and workspace, its connector and the plain connection the connector verifies against.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookTarget
{
    private string $workspaceId;
    private string $connectorKey;
    private string $connectorVersion;
    private Connector $connector;
    private ConnectorConnection $connection;

    public function __construct(string $workspaceId, string $connectorKey, string $connectorVersion, Connector $connector, ConnectorConnection $connection)
    {
        $this->workspaceId = $workspaceId;
        $this->connectorKey = $connectorKey;
        $this->connectorVersion = $connectorVersion;
        $this->connector = $connector;
        $this->connection = $connection;
    }

    public function connectionId(): string
    {
        return $this->connection->id();
    }

    public function workspaceId(): string
    {
        return $this->workspaceId;
    }

    public function connectorKey(): string
    {
        return $this->connectorKey;
    }

    public function connectorVersion(): string
    {
        return $this->connectorVersion;
    }

    public function connector(): Connector
    {
        return $this->connector;
    }

    public function connection(): ConnectorConnection
    {
        return $this->connection;
    }

    /**
     * The largest body the connector accepts; a longer one is refused before it is read in full.
     * @return int
     */
    public function maxBodyBytes(): int
    {
        return $this->connector->limits()->maxWebhookBytes();
    }
}
