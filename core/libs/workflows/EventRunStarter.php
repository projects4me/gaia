<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\IntegrationPayload;
use Gaia\Libraries\Runtime\JobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Logger\LoggerInterface;

/**
 * Starts the runs an outbox event triggers, inside the caller's transaction:
 * for each matching trigger node (only the node itself for an event about a
 * trigger node, such as a schedule's slot) of an Active workflow that
 * LoopGuard lets through, it launches the run once per (workflow, event,
 * trigger node), in the chain of the run that caused the event or in its own
 * (RunLauncher: the run, its first token and its first step job; Runtime D-005).
 * It remembers the runs its last call started, so the caller can tell about
 * them once its transaction commits (startedRuns).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventRunStarter
{
    /**
     * The job kind of a workflow step.
     */
    public const STEP_KIND = 'workflow.step';

    /**
     * The resource type of an event about a trigger node.
     */
    private const TRIGGER_NODE = 'Workflownode';

    /**
     * @var TriggerMatcher
     */
    private $matcher;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var OriginRunChain
     */
    private $chain;

    /**
     * @var RunLauncher
     */
    private $launcher;

    /**
     * @var LoopGuard
     */
    private $guard;

    /**
     * @var ChainBudget
     */
    private $budget;

    /**
     * @var WorkflowBudget
     */
    private $workflowBudget;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @var IntegrationPayload
     */
    private $integration;

    /**
     * @var array[] The runs the last start() call started, as startedRuns gives them.
     */
    private $startedRuns = [];

    /**
     * @param AdapterInterface         $db      The connection of the dispatcher's transaction.
     * @param JobQueue                 $jobs    Queues on the same connection.
     * @param LoggerInterface|null     $logger  Where refusals are logged; the global logger when null.
     * @param TriggerMatcher|null      $matcher
     * @param WorkflowGraphReader|null $graph
     * @param WorkflowVersionGraph|null $versions The published versions, which the runs' sub-processes are pinned to.
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?LoggerInterface $logger = null,
        ?TriggerMatcher $matcher = null,
        ?WorkflowGraphReader $graph = null,
        ?WorkflowVersionGraph $versions = null
    ) {
        $this->logger = $logger ?? (($GLOBALS['logger'] ?? null) instanceof LoggerInterface ? $GLOBALS['logger'] : null);
        $this->matcher = $matcher ?: new TriggerMatcher();
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->chain = new OriginRunChain($db);
        $this->launcher = new RunLauncher($db, $jobs, new SubProcessPins($this->graph, $versions));
        $this->guard = new LoopGuard();
        $this->budget = new ChainBudget($db);
        $this->workflowBudget = new WorkflowBudget($db);
        $this->integration = new IntegrationPayload();
    }

    /**
     * Starts the event's runs and queues their first steps.
     *
     * @param  array $event An outbox row: eventId, eventName, projectId, payload, origin (JSON or arrays), traceparent.
     * @return string[] The ids of the runs started; a run the event already started is not started again.
     */
    public function start(array $event)
    {
        $this->startedRuns = [];
        $eventName = (string) $event['eventName'];
        $projectId = isset($event['projectId']) && $event['projectId'] !== '' ? (string) $event['projectId'] : null;
        $payload = $this->inputs($event, $eventName, $projectId);

        $started = [];
        $target = self::targetNode($event);
        foreach ($this->matcher->matches($eventName, $projectId) as $node) {
            if ($target !== null && $node['nodeId'] !== $target) {
                continue;
            }
            $workflow = $this->graph->workflow($node['workflowId']);
            if ($workflow === null || $workflow['status'] !== WorkflowStatus::ACTIVE) {
                continue;
            }
            $refusal = $this->guard->refusal($workflow, $payload);
            if ($refusal === null && $this->budget->exhausted(LoopGuard::root($payload))) {
                $refusal = LoopGuard::CHAIN_BUDGET;
            }
            if ($refusal === null) {
                $refusal = $this->workflowBudget->refusal($workflow['id']);
            }
            if ($refusal !== null) {
                $this->refused($refusal, $workflow['id'], $payload);
                continue;
            }
            $resource = isset($payload['resource']) && is_array($payload['resource']) ? $payload['resource'] : [];
            $entityType = $resource['type'] ?? ($event['resourceType'] ?? null);
            $entityId = $resource['id'] ?? ($event['resourceId'] ?? null);
            // The run is pinned to the version its trigger node was matched in, and takes every step from it.
            $runId = $this->launcher->launch([
                'workflowId' => $workflow['id'],
                'workflowVersion' => $node['versionNumber'],
                'workflowVersionId' => $node['versionId'],
                'triggerNodeId' => $node['nodeId'],
                'eventName' => $eventName,
                'eventId' => (string) $event['eventId'],
                'entityType' => $entityType,
                'entityId' => $entityId,
                'projectId' => $projectId,
                'parentRunId' => LoopGuard::parentRunId($payload),
                'chain' => LoopGuard::root($payload),
                'depth' => LoopGuard::depth($payload),
                // An integration flow reads the event's allowlisted payload (Integrations D-002).
                'inputs' => $this->integration->inputsFor(
                    $payload,
                    WorkflowKind::isIntegrationFlow($workflow['kind'] ?? null),
                    [LoopGuard::KEY]
                ),
            // The matched node's kind is the event name (TriggerMatcher matches nodes of that kind).
            ], $eventName, $event['traceparent'] ?? null);
            if ($runId === null) {
                continue;
            }
            $started[] = $runId;
            $this->startedRuns[] = [
                'runId' => $runId,
                'workflowId' => $workflow['id'],
                'workflowVersionId' => $node['versionId'],
                'projectId' => $projectId,
                'entityType' => $entityType,
                'entityId' => $entityId,
            ];
        }

        return $started;
    }

    /**
     * The runs the last start() call started; none when it started none or failed before its first.
     * Only tell about them once the transaction they were started in has committed.
     *
     * @return array[] runId, workflowId, workflowVersionId, projectId, entityType, entityId.
     */
    public function startedRuns()
    {
        return $this->startedRuns;
    }

    /**
     * The run's inputs: the event's payload with its name, id and project, and
     * the runs that led to it (LoopGuard::KEY) from its origin.
     *
     * @param  array       $event
     * @param  string      $eventName
     * @param  string|null $projectId
     * @return array
     */
    private function inputs(array $event, $eventName, $projectId)
    {
        $payload = self::decoded($event['payload'] ?? []);
        $payload['eventName'] = $eventName;
        $payload['eventId'] = (string) $event['eventId'];
        if (!isset($payload['projectId']) || $payload['projectId'] === '') {
            $payload['projectId'] = $projectId;
        }
        $carried = $this->chain->carried(self::decoded($event['origin'] ?? []));
        if ($carried !== []) {
            $payload[LoopGuard::KEY] = $carried;
        }

        return $payload;
    }

    /**
     * The trigger node an event about a node (a schedule trigger's slot) is for: it starts that node only.
     *
     * @param  array $event
     * @return string|null
     */
    private static function targetNode(array $event)
    {
        $about = isset($event['resourceType']) ? (string) $event['resourceType'] : '';
        $id = isset($event['resourceId']) ? (string) $event['resourceId'] : '';

        return $about === self::TRIGGER_NODE && $id !== '' ? $id : null;
    }

    /**
     * @param  mixed $value JSON text or an array.
     * @return array
     */
    private static function decoded($value)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Logs a start LoopGuard refused, as one structured line.
     *
     * @param  string $refusal
     * @param  string $workflowId
     * @param  array  $payload
     * @return void
     */
    private function refused($refusal, $workflowId, array $payload)
    {
        if ($this->logger !== null) {
            $this->logger->info('workflow run refused', LoopGuard::refusalContext($refusal, $workflowId, $payload));
        }
    }
}
