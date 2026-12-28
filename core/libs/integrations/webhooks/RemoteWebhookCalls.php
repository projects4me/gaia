<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Execution\ConnectionHealth;
use Gaia\Libraries\Integrations\Execution\ConnectionKeyHolds;
use Gaia\Libraries\Integrations\Execution\DeliveryText;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Runtime\JobDeferred;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Di\Di;

/**
 * Prepares the remote call of a register or remove job from its webhook's connection (Integrations D-017), with the
 * refusals of an `integration.execute` job (D-006): a paused or disabled connection, or an open circuit not yet due,
 * defers the job (D-009); a `needs_attention` connection, a connector the registry does not know or that does not
 * implement RegistersWebhooks (WebhooksUnsupported), and credentials that cannot be opened refuse it (non-retryable).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookCalls
{
    private ConnectorRegistry $registry;
    private ConnectionHealth $connections;
    private ConnectionKeyHolds $holds;
    private ConnectionCredentials $credentials;

    /**
     * @param ConnectorRegistry $registry
     * @param ConnectionHealth $connections Reads the connection on the job's connection
     * @param ConnectionKeyHolds $holds Decides when the job waits
     * @param ConnectionCredentials|null $credentials
     */
    public function __construct(
        ConnectorRegistry $registry,
        ConnectionHealth $connections,
        ConnectionKeyHolds $holds,
        ?ConnectionCredentials $credentials = null
    ) {
        $this->registry = $registry;
        $this->connections = $connections;
        $this->holds = $holds;
        $this->credentials = $credentials ?? new ConnectionCredentials();
    }

    /**
     * The calls of a job on $db, with the registry from the DI (D-008), or the registry file where the DI has none.
     *
     * @param AdapterInterface $db The job's connection
     * @return RemoteWebhookCalls
     */
    public static function on(AdapterInterface $db): self
    {
        $di = Di::getDefault();
        $registry = $di !== null && $di->has(ConnectorRegistry::SERVICE)
            ? $di->getShared(ConnectorRegistry::SERVICE)
            : ConnectorRegistry::fromFile();

        return new self(
            $registry,
            new ConnectionHealth($db),
            new ConnectionKeyHolds($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()))
        );
    }

    /**
     * @param string $connectionId
     * @return RemoteWebhookCall|null Null when the connection no longer exists
     * @throws JobDeferred While the connection is paused, disabled or its circuit is open
     * @throws WebhooksUnsupported When the connector is unknown or does not implement RegistersWebhooks
     * @throws NonRetryableJobError When the call cannot be made
     */
    public function prepare(string $connectionId): ?RemoteWebhookCall
    {
        $row = $this->connections->find($connectionId);
        if ($row === null) {
            return null;
        }
        $deferral = $this->holds->deferral($row);
        if ($deferral !== null) {
            throw $deferral;
        }
        if ($row['status'] !== ConnectionStatus::ACTIVE) {
            throw new NonRetryableJobError(
                "Integration connection {$connectionId} is {$row['status']}, not " . ConnectionStatus::ACTIVE . '.'
            );
        }
        try {
            $connector = $this->registry->get((string) $row['connectorKey'], (string) $row['connectorVersion']);
        } catch (ConnectorNotFound $notFound) {
            throw new WebhooksUnsupported($notFound->getMessage(), 0, $notFound);
        }
        if (!$connector instanceof RegistersWebhooks) {
            throw new WebhooksUnsupported("The connector of integration connection {$connectionId} cannot register webhooks.");
        }
        try {
            $secrets = $this->credentials->open($row['credentials']);
        } catch (\RuntimeException $sealed) {
            throw new NonRetryableJobError(
                "The credentials of integration connection {$connectionId} cannot be opened.",
                0,
                $sealed
            );
        }

        return new RemoteWebhookCall(
            $connector,
            new ConnectorConnection($connectionId, ConnectionCredentials::decode($row['config']) ?? [], $secrets),
            new DeliveryText(array_values($secrets))
        );
    }
}
