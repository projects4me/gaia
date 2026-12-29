<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\Links\LinkStore;
use Gaia\Libraries\Runtime\JobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Logger\LoggerInterface;

/**
 * Starts the runs a stored webhook delivery triggers, inside the caller's transaction (Workflows D-016): for each
 * inbound_webhook trigger in an Active integration flow of the delivery's workspace whose connection (by name) is the
 * delivery's connection and whose event type is the delivery's, it launches the run once per (workflow, inbox row,
 * trigger node), pinned to the version the trigger was matched in (RunLauncher: the run, its first token and its
 * first step job). The run acts as the connection's service user and reads the parsed event. When the event names a
 * remote record linked to a Gaia record through the connection (Integrations D-015), the run's record is that Gaia
 * record and its inputs carry it as `linked`, so connector_action nodes in the run target it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InboxRunStarter
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var ActiveTriggerNodes
     */
    private $nodes;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var RunLauncher
     */
    private $launcher;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @var LinkStore
     */
    private $links;

    /**
     * @param AdapterInterface         $db     The connection of the dispatcher's transaction.
     * @param JobQueue                 $jobs   Queues on the same connection.
     * @param LoggerInterface|null     $logger   Where skipped deliveries are logged; not logged when null.
     * @param ActiveTriggerNodes|null  $nodes
     * @param WorkflowGraphReader|null $graph
     * @param RunLauncher|null         $launcher Launches on $db and $jobs when null.
     * @param LinkStore|null           $links    Reads links on $db when null.
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?LoggerInterface $logger = null,
        ?ActiveTriggerNodes $nodes = null,
        ?WorkflowGraphReader $graph = null,
        ?RunLauncher $launcher = null,
        ?LinkStore $links = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->nodes = $nodes ?: new ActiveTriggerNodes();
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->launcher = $launcher ?: new RunLauncher($db, $jobs, new SubProcessPins($this->graph));
        $this->links = $links ?: new LinkStore($db);
    }

    /**
     * Starts the delivery's runs and queues their first steps.
     *
     * @param  array $row An integration_inbox row: id, connectionId, workspaceId, deliveryId, eventType, payload,
     *                    remoteType and remoteId (null or absent when the event names no remote record).
     * @return array[] One entry per matching flow: workflowId and runId (null when this row already started it);
     *                 empty when no flow matches.
     */
    public function start(array $row): array
    {
        $connection = $this->connection((string) $row['connectionId']);
        if ($connection === null) {
            return [];
        }
        $workspaceId = (string) $row['workspaceId'];
        $eventType = (string) $row['eventType'];
        $matched = [];
        $linked = null;
        $linkRead = false;
        foreach ($this->nodes->ofKind(NodeKindCatalog::INBOUND_WEBHOOK, null, $workspaceId) as $node) {
            if ($node['workspaceId'] !== $workspaceId || !self::listensTo($node['config'], $connection['name'], $eventType)) {
                continue;
            }
            $workflow = $this->graph->workflow($node['workflowId']);
            if (
                $workflow === null
                || $workflow['status'] !== WorkflowStatus::ACTIVE
                || !WorkflowKind::isIntegrationFlow($workflow['kind'] ?? null)
            ) {
                continue;
            }
            if ($connection['serviceUserId'] === '') {
                // Without its service user the run would act as no one (Integrations D-004): leave the flow out.
                $this->skipped($row, $node['workflowId']);
                continue;
            }
            $budget = (new WorkflowBudget($this->db))->refusal($node['workflowId']);
            if ($budget !== null) {
                // Over its budget (Limits D-004): the delivery starts no run, like a flow without a service user.
                $this->refusedByBudget($row, $node['workflowId'], $budget);
                continue;
            }
            if (!$linkRead) {
                // Read once per delivery, and only when a flow will run.
                $linked = $this->linked($row);
                $linkRead = true;
            }
            $matched[] = [
                'workflowId' => $node['workflowId'],
                'runId' => $this->launch($row, $node, $connection, $linked),
            ];
        }

        return $matched;
    }

    /**
     * @param  array $row
     * @param  array $node       As ActiveTriggerNodes gives it.
     * @param  array $connection name, serviceUserId
     * @param  array|null $linked  entityType, localId, remoteKey of the linked Gaia record; null without one.
     * @return string|null
     */
    private function launch(array $row, array $node, array $connection, ?array $linked): ?string
    {
        $payload = json_decode((string) ($row['payload'] ?? ''), true);

        return $this->launcher->launch([
            'workflowId' => $node['workflowId'],
            'workflowVersion' => $node['versionNumber'],
            'workflowVersionId' => $node['versionId'],
            'triggerNodeId' => $node['nodeId'],
            'eventName' => NodeKindCatalog::INBOUND_WEBHOOK,
            // The inbox row is the event: a second dispatch of it finds the run already started (EventRuns).
            'eventId' => (string) $row['id'],
            // With a link the run's record is the linked Gaia record (RunContext::record), which connector_action
            // steps target (Integrations D-014, D-015).
            'entityType' => $linked['entityType'] ?? null,
            'entityId' => $linked['localId'] ?? null,
            'projectId' => null,
            'parentRunId' => null,
            'chain' => null,
            'depth' => 0,
            'actingUserId' => $connection['serviceUserId'],
            'inputs' => [
                'eventName' => NodeKindCatalog::INBOUND_WEBHOOK,
                'eventId' => (string) $row['id'],
                'eventType' => (string) $row['eventType'],
                'deliveryId' => (string) $row['deliveryId'],
                'connection' => $connection['name'],
                'event' => is_array($payload) ? $payload : [],
                'linked' => $linked,
                // The remote record the delivery is about, which a create_issue step links the issue it creates to
                // (Integrations D-027).
                'remote' => self::remote($row),
            ],
        ], NodeKindCatalog::INBOUND_WEBHOOK);
    }

    /**
     * The remote record the delivery names (Integrations D-015, D-027). The inbox keeps no key or URL of it, so
     * both are null.
     *
     * @param  array $row
     * @return array|null connectionId, workspaceId, type, id, key, url; null when the delivery names none
     */
    private static function remote(array $row): ?array
    {
        $remoteType = (string) ($row['remoteType'] ?? '');
        $remoteId = (string) ($row['remoteId'] ?? '');
        if ($remoteType === '' || $remoteId === '') {
            return null;
        }

        return [
            'connectionId' => (string) $row['connectionId'],
            'workspaceId' => (string) $row['workspaceId'],
            'type' => $remoteType,
            'id' => $remoteId,
            'key' => null,
            'url' => null,
        ];
    }

    /**
     * The Gaia record linked to the remote record the delivery names, through its connection (Integrations D-015).
     *
     * @param  array $row
     * @return array|null entityType, localId, remoteKey; null when the delivery names no remote record or it has no link
     */
    private function linked(array $row): ?array
    {
        $remoteType = (string) ($row['remoteType'] ?? '');
        $remoteId = (string) ($row['remoteId'] ?? '');
        if ($remoteType === '' || $remoteId === '') {
            return null;
        }
        $link = $this->links->findByRemote((string) $row['connectionId'], $remoteType, $remoteId);
        if ($link === null) {
            return null;
        }

        return [
            'entityType' => (string) $link['entityType'],
            'localId' => (string) $link['localId'],
            'remoteKey' => isset($link['remoteKey']) ? (string) $link['remoteKey'] : null,
        ];
    }

    /**
     * Whether the trigger's config names this connection and event type.
     *
     * @param  mixed  $config
     * @param  string $connectionName
     * @param  string $eventType
     * @return bool
     */
    private static function listensTo($config, string $connectionName, string $eventType): bool
    {
        if (!is_array($config) || !is_string($config['connection'] ?? null) || !is_string($config['eventType'] ?? null)) {
            return false;
        }

        return trim($config['connection']) === $connectionName && $config['eventType'] === $eventType;
    }

    /**
     * The live connection the delivery came in on.
     *
     * @param  string $connectionId
     * @return array|null name, serviceUserId; null when it is gone
     */
    private function connection(string $connectionId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT name, "serviceUserId" FROM integration_connections WHERE id = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$connectionId]
        );

        return $row ? ['name' => (string) $row['name'], 'serviceUserId' => (string) ($row['serviceUserId'] ?? '')] : null;
    }

    /**
     * @param  array  $row
     * @param  string $workflowId
     * @return void
     */
    private function skipped(array $row, string $workflowId): void
    {
        if ($this->logger !== null) {
            $this->logger->warning('integration flow not started: the connection has no service user', [
                'inbox_id' => (string) $row['id'],
                'connection_id' => (string) $row['connectionId'],
                'workflow_id' => $workflowId,
            ]);
        }
    }

    /**
     * @param  array  $row
     * @param  string $workflowId
     * @param  string $reason     WorkflowBudget::RUNS or TIME.
     * @return void
     */
    private function refusedByBudget(array $row, string $workflowId, string $reason): void
    {
        if ($this->logger !== null) {
            $this->logger->warning('workflow run refused', [
                'reason' => $reason,
                'inbox_id' => (string) $row['id'],
                'workflow_id' => $workflowId,
            ]);
        }
    }
}
