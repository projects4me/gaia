<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The system's reads and writes of `integration_webhooks` for the register and remove jobs (Integrations D-017). They
 * skip the model's behaviours, as the connection health writes do (D-006): they are the system's, not an admin's
 * edit. Each write names the status it expects, so a job never overwrites a state a later request gave the row.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookRows
{
    private AdapterInterface $db;

    /**
     * @param AdapterInterface $db The job's connection
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * The live webhook, locked until the job's transaction ends.
     *
     * @param string $id
     * @return array|null id, connectionId, workspaceId, scope, callbackUrl, remoteWebhookId, status
     */
    public function lock(string $id): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, "connectionId", "workspaceId", scope, "callbackUrl", "remoteWebhookId", status'
            . ' FROM integration_webhooks WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$id]
        );

        return $row ?: null;
    }

    /**
     * A pending webhook the remote created: active, with its remote id.
     *
     * @param string $id
     * @param string $remoteWebhookId
     * @return void
     */
    public function activate(string $id, string $remoteWebhookId): void
    {
        $this->db->execute(
            'UPDATE integration_webhooks SET status = ?, "remoteWebhookId" = ?, error = NULL, "dateModified" = ?'
            . ' WHERE id = ? AND status = ? AND deleted = false',
            [RemoteWebhookStatus::ACTIVE, $remoteWebhookId, self::now(), $id, RemoteWebhookStatus::PENDING]
        );
    }

    /**
     * A webhook whose job gave up: failed, with the masked reason.
     *
     * @param string $id
     * @param string $from The status the job worked on (pending or removing)
     * @param string $error Already masked
     * @return void
     */
    public function fail(string $id, string $from, string $error): void
    {
        $this->db->execute(
            'UPDATE integration_webhooks SET status = ?, error = ?, "dateModified" = ? WHERE id = ? AND status = ?'
            . ' AND deleted = false',
            [RemoteWebhookStatus::FAILED, $error, self::now(), $id, $from]
        );
    }

    /**
     * A webhook the remote no longer has: soft-deleted.
     *
     * @param string $id
     * @return void
     */
    public function removed(string $id): void
    {
        $this->db->execute(
            'UPDATE integration_webhooks SET deleted = true, "dateModified" = ? WHERE id = ? AND status = ?'
            . ' AND deleted = false',
            [self::now(), $id, RemoteWebhookStatus::REMOVING]
        );
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
