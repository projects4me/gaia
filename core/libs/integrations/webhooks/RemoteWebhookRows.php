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
 * Locks (D-018): every writer of a row's status takes it FOR UPDATE first (the remove job, a delete, a secret reset),
 * while the register job holds it only FOR KEY SHARE during the remote call. A delete or reset then still waits for a
 * registration in flight, but the handshake the remote sends during that call can write the row's handshakeSecret
 * (an update of no key column, which KEY SHARE lets through) instead of waiting for the call it is part of.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookRows
{
    private const REGISTER_LOCK = 'integration.webhook.register:';

    private AdapterInterface $db;

    /**
     * @param AdapterInterface $db The job's connection
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * The live webhook for the register job, locked FOR KEY SHARE until the job's transaction ends: status changes
     * wait for it, the handshake's write does not. An advisory lock on the id keeps two attempts of the job apart.
     *
     * @param string $id
     * @return array|null id, connectionId, workspaceId, scope, callbackUrl, remoteWebhookId, status
     */
    public function claim(string $id): ?array
    {
        $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', Enum::FETCH_ASSOC, [self::REGISTER_LOCK . $id]);
        $row = $this->db->fetchOne(
            'SELECT id, "connectionId", "workspaceId", scope, "callbackUrl", "remoteWebhookId", status'
            . ' FROM integration_webhooks WHERE id = ? AND deleted = false FOR KEY SHARE',
            Enum::FETCH_ASSOC,
            [$id]
        );

        return $row ?: null;
    }

    /**
     * Lock a webhook before its status is changed (a delete), until the caller's transaction ends; it waits for a
     * register job holding it.
     *
     * @param string $id
     * @return void
     */
    public function lockForStatusChange(string $id): void
    {
        $this->db->fetchAll('SELECT id FROM integration_webhooks WHERE id = ? FOR UPDATE', Enum::FETCH_ASSOC, [$id]);
    }

    /**
     * Lock a connection's pending and active webhooks before their status is changed (a secret reset), in id order so
     * two callers cannot deadlock; it waits for a register job holding one.
     *
     * @param string $connectionId
     * @return void
     */
    public function lockLiveForStatusChange(string $connectionId): void
    {
        $this->db->fetchAll(
            'SELECT id FROM integration_webhooks WHERE "connectionId" = ? AND deleted = false AND status IN (?, ?)'
            . ' ORDER BY id FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$connectionId, RemoteWebhookStatus::PENDING, RemoteWebhookStatus::ACTIVE]
        );
    }

    /**
     * The live webhook for the remove job, locked FOR UPDATE until the job's transaction ends.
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
