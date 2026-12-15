<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\ConnectionStatus;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Reads a connection for a connector call and keeps its health (Integrations D-005), on the caller's connection so the
 * writes join its transaction: a call that needs attention (401, 403) sets the connection needs_attention and adds one
 * to failureStreak; a call that returns resets failureStreak. The writes skip the model's behaviours on purpose: they
 * are the system's, not an admin's edit, so they need no workspace-admin check and leave no audit entry.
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
     * @return array|null id, workspaceId, connectorKey, connectorVersion, credentials, config, status, failureStreak;
     *                    null when there is no live connection with the id
     */
    public function find(string $connectionId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, "workspaceId", "connectorKey", "connectorVersion", credentials, config, status, "failureStreak"'
            . ' FROM integration_connections WHERE id = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$connectionId]
        );

        return $row ?: null;
    }

    /**
     * A call needed a person's attention: set the connection needs_attention and count the failure. Written after
     * the attempt's rollback, so only an active connection is marked: one an admin paused, disabled or deleted
     * meanwhile keeps that state, and a second late failure does not count again.
     *
     * @param string $connectionId
     * @return void
     */
    public function needsAttention(string $connectionId): void
    {
        $this->db->execute(
            'UPDATE integration_connections SET status = ?, "failureStreak" = COALESCE("failureStreak", 0) + 1,'
            . ' "dateModified" = (now() AT TIME ZONE \'UTC\') WHERE id = ? AND deleted = false AND status = ?',
            [ConnectionStatus::NEEDS_ATTENTION, $connectionId, ConnectionStatus::ACTIVE]
        );
    }

    /**
     * A call returned: reset the failure streak.
     *
     * @param string $connectionId
     * @return void
     */
    public function succeeded(string $connectionId): void
    {
        $this->db->execute(
            'UPDATE integration_connections SET "failureStreak" = 0 WHERE id = ? AND "failureStreak" <> 0',
            [$connectionId]
        );
    }
}
