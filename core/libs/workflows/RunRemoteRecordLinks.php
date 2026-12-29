<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\Links\LinkConflict;
use Gaia\Libraries\Integrations\Links\LinkStore;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Links a record a step creates to the remote record its run is about (Integrations D-027): the run's `remote`
 * input, which an inbound_webhook run gets from its delivery (InboxRunStarter). It reads the remote record only in an
 * integration flow, on a live connection of the flow's workspace, and refuses one already linked, so a redelivered or
 * replayed create makes nothing. It works on Gaia's shared `db`, so the link joins the step's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunRemoteRecordLinks
{
    /**
     * @var AdapterInterface|null
     */
    private $db;

    /**
     * @var LinkStore|null
     */
    private $links;

    /**
     * @param AdapterInterface|null $db Gaia's shared `db` when null, taken on first use.
     */
    public function __construct(?AdapterInterface $db = null)
    {
        $this->db = $db;
    }

    /**
     * The remote record the run is about.
     *
     * @param  RunContext $context
     * @return array|null connectionId, workspaceId, type, id, key, url; null when the run names none or is not an
     *                    integration flow's
     * @throws WorkflowStepException When the remote record is malformed, or its connection is not a live one of the
     *                               flow's workspace.
     */
    public function remote(RunContext $context)
    {
        $remote = $context->payload['remote'] ?? null;
        if ($remote === null || !WorkflowKind::isIntegrationFlow($context->workflow['kind'] ?? null)) {
            return null;
        }
        if (!is_array($remote)) {
            throw new WorkflowStepException("The run's remote record is malformed.");
        }
        foreach (['connectionId', 'workspaceId', 'type', 'id'] as $field) {
            if (!is_string($remote[$field] ?? null) || trim($remote[$field]) === '') {
                throw new WorkflowStepException("The run's remote record has no {$field}.");
            }
        }
        $workspaceId = (string) ($context->workflow['workspaceId'] ?? '');
        if ($remote['workspaceId'] !== $workspaceId || !$this->liveConnection($remote['connectionId'], $workspaceId)) {
            throw new WorkflowStepException("The run's remote record is not on a connection of the flow's workspace.");
        }

        return [
            'connectionId' => $remote['connectionId'],
            'workspaceId' => $remote['workspaceId'],
            'type' => $remote['type'],
            'id' => $remote['id'],
            'key' => self::optional($remote['key'] ?? null),
            'url' => self::optional($remote['url'] ?? null),
        ];
    }

    /**
     * Refuses a remote record already linked to a Gaia record of its connection, before anything is created.
     *
     * @param  array $remote As remote() gives it.
     * @return void
     * @throws RemoteRecordLinked
     */
    public function refuseLinked(array $remote)
    {
        $link = $this->links()->findByRemote($remote['connectionId'], $remote['type'], $remote['id']);
        if ($link !== null) {
            throw new RemoteRecordLinked(self::linked($link['entityType'], $link['localId'], $remote));
        }
    }

    /**
     * Links the created record to the remote record.
     *
     * @param  array  $remote     As remote() gives it.
     * @param  string $entityType The Gaia model name, e.g. Issue
     * @param  string $localId
     * @return void
     * @throws RemoteRecordLinked When a concurrent step linked the remote record first; the step fails, so its
     *                            transaction's savepoint drops the created record.
     */
    public function link(array $remote, $entityType, $localId)
    {
        try {
            $this->links()->link(
                $remote['connectionId'],
                $remote['workspaceId'],
                $entityType,
                $localId,
                $remote['type'],
                $remote['id'],
                $remote['key'],
                $remote['url']
            );
        } catch (LinkConflict $conflict) {
            $link = $this->links()->findByRemote($remote['connectionId'], $remote['type'], $remote['id']);
            throw new RemoteRecordLinked(
                self::linked($link['entityType'] ?? '', $link['localId'] ?? '', $remote),
                $conflict
            );
        }
    }

    /**
     * @param  string $connectionId
     * @param  string $workspaceId
     * @return bool
     */
    private function liveConnection($connectionId, $workspaceId)
    {
        $row = $this->db()->fetchOne(
            'SELECT id FROM integration_connections WHERE id = ? AND "workspaceId" = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$connectionId, $workspaceId]
        );

        return is_array($row);
    }

    /**
     * @param  string $entityType
     * @param  string $localId
     * @param  array  $remote
     * @return array
     */
    private static function linked($entityType, $localId, array $remote)
    {
        return [
            'entityType' => (string) $entityType,
            'localId' => (string) $localId,
            'remoteType' => $remote['type'],
            'remoteId' => $remote['id'],
        ];
    }

    /**
     * @param  mixed $value
     * @return string|null A non-blank string, else null.
     */
    private static function optional($value)
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @return LinkStore
     */
    private function links()
    {
        if ($this->links === null) {
            $this->links = new LinkStore($this->db());
        }

        return $this->links;
    }

    /**
     * @return AdapterInterface
     */
    private function db()
    {
        if ($this->db === null) {
            $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        }

        return $this->db;
    }
}
