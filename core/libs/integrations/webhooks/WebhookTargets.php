<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\HookSecret;
use Gaia\MVC\Models\Integrationconnection;
use Phalcon\Di\Di;

/**
 * Finds the connection a webhook delivery is for (Integrations D-007), before its body is read: the connection exists,
 * is active, the hook secret matches its stored hash, its connector is registered and its credentials open. Anything
 * else is a WebhookRefused. WebhookIntake then verifies and stores the delivery.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookTargets
{
    private ?ConnectorRegistry $registry;
    private ?ConnectionCredentials $credentials;

    /**
     * @param ConnectorRegistry|null $registry The DI's connectorRegistry when null
     * @param ConnectionCredentials|null $credentials The configured key when null
     */
    public function __construct(?ConnectorRegistry $registry = null, ?ConnectionCredentials $credentials = null)
    {
        $this->registry = $registry;
        $this->credentials = $credentials;
    }

    /**
     * The connection a delivery is for, when the caller knows its hook secret.
     * @param string $connectionId
     * @param string $secret
     * @return WebhookTarget
     * @throws WebhookRefused
     */
    public function target(string $connectionId, string $secret): WebhookTarget
    {
        $connection = $connectionId === '' ? null : $this->findConnection($connectionId);
        if ($connection === null) {
            throw new WebhookRefused(WebhookRefused::UNKNOWN_CONNECTION);
        }
        if (!HookSecret::matches($secret, isset($connection['hookSecret']) ? (string) $connection['hookSecret'] : null)) {
            throw new WebhookRefused(WebhookRefused::WRONG_SECRET);
        }
        if ((string) ($connection['status'] ?? '') !== ConnectionStatus::ACTIVE) {
            throw new WebhookRefused(WebhookRefused::INACTIVE_CONNECTION);
        }
        $key = (string) ($connection['connectorKey'] ?? '');
        $version = (string) ($connection['connectorVersion'] ?? '');
        if (!$this->registry()->has($key, $version)) {
            throw new WebhookRefused(WebhookRefused::UNKNOWN_CONNECTOR);
        }

        try {
            $credentials = $this->credentials()->open($connection['credentials'] ?? null);
        } catch (\RuntimeException $e) {
            throw new WebhookRefused(WebhookRefused::UNREADABLE_CREDENTIALS);
        }

        return new WebhookTarget(
            (string) ($connection['workspaceId'] ?? ''),
            $key,
            $version,
            $this->registry()->get($key, $version),
            new ConnectorConnection(
                (string) $connection['id'],
                ConnectionCredentials::decode($connection['config'] ?? null) ?? [],
                $credentials
            )
        );
    }

    /**
     * The stored connection row, or null when there is none (or it is deleted).
     * @param string $connectionId
     * @return array|null
     */
    protected function findConnection(string $connectionId): ?array
    {
        $connection = Integrationconnection::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $connectionId],
        ]);

        return $connection ? $connection->toArray() : null;
    }

    private function registry(): ConnectorRegistry
    {
        if ($this->registry === null) {
            $this->registry = Di::getDefault()->getShared(ConnectorRegistry::SERVICE);
        }

        return $this->registry;
    }

    private function credentials(): ConnectionCredentials
    {
        if ($this->credentials === null) {
            $this->credentials = new ConnectionCredentials();
        }

        return $this->credentials;
    }
}
