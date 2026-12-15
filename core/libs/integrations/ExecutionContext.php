<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What one execute() call runs with (Integrations D-001): the connection, the idempotency key the connector sends
 * when its operation supports one (a retried job sends the same key) and the W3C traceparent to pass on.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ExecutionContext
{
    private ConnectorConnection $connection;
    private ?string $idempotencyKey;
    private ?string $traceparent;

    public function __construct(ConnectorConnection $connection, ?string $idempotencyKey = null, ?string $traceparent = null)
    {
        $this->connection = $connection;
        $this->idempotencyKey = $idempotencyKey;
        $this->traceparent = $traceparent;
    }

    public function connection(): ConnectorConnection
    {
        return $this->connection;
    }

    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    public function traceparent(): ?string
    {
        return $this->traceparent;
    }
}
