<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Logger\LoggerInterface;

/**
 * Starts the runs a stored webhook delivery triggers, inside the caller's transaction (Workflows D-016): for each
 * inbound_webhook trigger in an Active integration flow of the delivery's workspace whose connection (by name) is the
 * delivery's connection and whose event type is the delivery's, it launches the run once per (workflow, inbox row,
 * trigger node), pinned to the version the trigger was matched in (RunLauncher: the run, its first token and its
 * first step job). The run acts as the connection's service user and reads the parsed event.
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
     * @param AdapterInterface         $db     The connection of the dispatcher's transaction.
     * @param JobQueue                 $jobs   Queues on the same connection.
     * @param LoggerInterface|null     $logger   Where skipped deliveries are logged; not logged when null.
     * @param ActiveTriggerNodes|null  $nodes
     * @param WorkflowGraphReader|null $graph
     * @param RunLauncher|null         $launcher Launches on $db and $jobs when null.
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?LoggerInterface $logger = null,
        ?ActiveTriggerNodes $nodes = null,
        ?WorkflowGraphReader $graph = null,
        ?RunLauncher $launcher = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->nodes = $nodes ?: new ActiveTriggerNodes();
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->launcher = $launcher ?: new RunLauncher($db, $jobs, new SubProcessPins($this->graph));
    }

    /**
     * Starts the delivery's runs and queues their first steps.
     *
     * @param  array $row An integration_inbox row: id, connectionId, workspaceId, deliveryId, eventType, payload.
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
            $matched[] = [
                'workflowId' => $node['workflowId'],
                'runId' => $this->launch($row, $node, $connection),
            ];
        }

        return $matched;
    }

    /**
     * @param  array $row
     * @param  array $node       As ActiveTriggerNodes gives it.
     * @param  array $connection name, serviceUserId
     * @return string|null
     */
    private function launch(array $row, array $node, array $connection): ?string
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
            'entityType' => null,
            'entityId' => null,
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
            ],
        ], NodeKindCatalog::INBOUND_WEBHOOK);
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
