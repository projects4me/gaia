<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\ConnectionStatus;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Reads a connection for a connector call and marks it when a call needs a person (Integrations D-006), on the caller's
 * connection so the write joins its transaction: a call that needs attention (401, 403) sets the connection
 * needs_attention. The failure streak and the circuit are CircuitBreaker's (D-009). The write skips the model's
 * behaviours on purpose: it is the system's, not an admin's edit, so it needs no workspace-admin check and leaves no
 * audit entry.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionHealth
{
    private AdapterInterface $db;

    /**
     * @param AdapterInterface $db
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * A live connection's row.
     *
     * @param string $connectionId
     * @return array|null id, workspaceId, connectorKey, connectorVersion, credentials, config, status, failureStreak,
     *                    circuitState, circuitRetryAt; null when there is no live connection with the id
     */
    public function find(string $connectionId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, "workspaceId", "connectorKey", "connectorVersion", credentials, config, status, "failureStreak",'
            . ' "circuitState", "circuitRetryAt"'
            . ' FROM integration_connections WHERE id = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$connectionId]
        );

        return $row ?: null;
    }

    /**
     * A call needed a person's attention: set the connection needs_attention. Written after the attempt's rollback,
     * so only an active connection is marked: one an admin paused, disabled or deleted meanwhile keeps that state.
     *
     * @param string $connectionId
     * @return void
     */
    public function needsAttention(string $connectionId): void
    {
        $this->db->execute(
            'UPDATE integration_connections SET status = ?,'
            . ' "dateModified" = (now() AT TIME ZONE \'UTC\') WHERE id = ? AND deleted = false AND status = ?',
            [ConnectionStatus::NEEDS_ATTENTION, $connectionId, ConnectionStatus::ACTIVE]
        );
    }
}
