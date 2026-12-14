<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Logger\LoggerInterface;

/**
 * Starts the runs an outbox event triggers, inside the caller's transaction:
 * for each matching trigger node (only the node itself for an event about a
 * trigger node, such as a schedule's slot) of an Active workflow that
 * LoopGuard lets through, it records the run once per (workflow, event,
 * trigger node), in the chain of the run that caused the event or in its own,
 * opens the run's first token at the trigger node (RunTokens) and queues the
 * run's first step, the trigger node, as a workflow.step job for that token
 * on the lane of the node's side-effect class (Runtime D-005).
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
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var TriggerMatcher
     */
    private $matcher;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var NodeKindCatalog
     */
    private $kinds;

    /**
     * @var OriginRunChain
     */
    private $chain;

    /**
     * @var EventRuns
     */
    private $runs;

    /**
     * @var LoopGuard
     */
    private $guard;

    /**
     * @var RunTokens
     */
    private $tokens;

    /**
     * @var ChainBudget
     */
    private $budget;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @param AdapterInterface         $db      The connection of the dispatcher's transaction.
     * @param JobQueue                 $jobs    Queues on the same connection.
     * @param LoggerInterface|null     $logger  Where refusals are logged; the global logger when null.
     * @param TriggerMatcher|null      $matcher
     * @param WorkflowGraphReader|null $graph
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?LoggerInterface $logger = null,
        ?TriggerMatcher $matcher = null,
        ?WorkflowGraphReader $graph = null
    ) {
        $this->jobs = $jobs;
        $this->logger = $logger ?? (($GLOBALS['logger'] ?? null) instanceof LoggerInterface ? $GLOBALS['logger'] : null);
        $this->matcher = $matcher ?: new TriggerMatcher();
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->kinds = new NodeKindCatalog();
        $this->chain = new OriginRunChain($db);
        $this->runs = new EventRuns($db);
        $this->guard = new LoopGuard();
        $this->tokens = new RunTokens($db);
        $this->budget = new ChainBudget($db);
    }

    /**
     * Starts the event's runs and queues their first steps.
     *
     * @param  array $event An outbox row: eventId, eventName, projectId, payload, origin (JSON or arrays), traceparent.
     * @return string[] The ids of the runs started; a run the event already started is not started again.
     */
    public function start(array $event)
    {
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
            if ($refusal !== null) {
                $this->refused($refusal, $workflow['id'], $payload);
                continue;
            }
            $resource = isset($payload['resource']) && is_array($payload['resource']) ? $payload['resource'] : [];
            // The run is pinned to the version its trigger node was matched in, and takes every step from it.
            $runId = $this->runs->start([
                'workflowId' => $workflow['id'],
                'workflowVersion' => $node['versionNumber'],
                'workflowVersionId' => $node['versionId'],
                'triggerNodeId' => $node['nodeId'],
                'eventName' => $eventName,
                'eventId' => (string) $event['eventId'],
                'entityType' => $resource['type'] ?? ($event['resourceType'] ?? null),
                'entityId' => $resource['id'] ?? ($event['resourceId'] ?? null),
                'projectId' => $projectId,
                'parentRunId' => LoopGuard::parentRunId($payload),
                'chain' => LoopGuard::root($payload),
                'depth' => LoopGuard::depth($payload),
                'inputs' => $payload,
            ]);
            if ($runId === null) {
                continue;
            }
            $tokenId = $this->tokens->open($runId, $node['nodeId']);
            $this->jobs->enqueue(new NewJob(
                // The matched node's kind is the event name (TriggerMatcher matches nodes of that kind).
                $this->kinds->laneOf($eventName),
                self::STEP_KIND,
                ['runId' => $runId, 'tokenId' => $tokenId, 'nodeId' => $node['nodeId'], 'sequence' => 1],
                [
                    'idempotencyKey' => $runId . ':1',
                    'runId' => $runId,
                    'concurrencyKey' => WorkflowStepQueue::concurrencyKey($runId),
                    'traceparent' => isset($event['traceparent']) && $event['traceparent'] !== ''
                        ? (string) $event['traceparent'] : null,
                ]
            ));
            $started[] = $runId;
        }

        return $started;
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
