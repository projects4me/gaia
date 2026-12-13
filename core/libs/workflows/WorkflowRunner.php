<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Runs a workflow for one event: walks its graph from the trigger node,
 * evaluates each condition, carries out each action and writes every step
 * to the run history. The run ends at an `end` node or at a port with no
 * edge (completed), or at the first step that fails (failed). At an actor
 * step it waits: the actor's answer (an agent's report, a user's reply, a
 * timeout) resumes it on the port the answer names.
 *
 * Actions are not checked against anyone's ACL: whoever may create a
 * workflow decides what it does. Changes to existing records are made as
 * the workflow's owner (or whoever created it); records a step creates
 * belong to the project member the step names.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowRunner implements WorkflowEngine, WaitingStepResumer
{
    /**
     * The most steps one run takes, so a cycle in the graph ends.
     */
    public const MAX_STEPS = WorkflowWalk::MAX_STEPS;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var WorkflowWalk
     */
    private $walk;

    /**
     * @var RunJournal
     */
    private $journal;

    /**
     * @var WorkflowStep
     */
    private $steps;

    /**
     * @var RunNotices
     */
    private $notices;

    /**
     * @var LoopGuard
     */
    private $guard;

    /**
     * @var WorkflowChangeEvents|null
     */
    private $events;

    /**
     * @param WorkflowChangeEvents|null $events  Raises the events of the run's changes; none when null.
     * @param WorkflowGraphReader|null  $graph
     * @param RunJournal|null           $journal
     * @param ActionCatalog|null        $actions
     * @param UserSelector|null         $users
     * @param ActorCatalog|null         $actors
     * @param AgentRunRequests|null     $requests Tells agents' runtimes about their steps; none when null.
     * @param WorkflowRunEvents|null    $runEvents Told when a run completes or fails; none when null.
     */
    public function __construct(
        ?WorkflowChangeEvents $events = null,
        ?WorkflowGraphReader $graph = null,
        ?RunJournal $journal = null,
        ?ActionCatalog $actions = null,
        ?UserSelector $users = null,
        ?ActorCatalog $actors = null,
        ?AgentRunRequests $requests = null,
        ?WorkflowRunEvents $runEvents = null
    ) {
        $this->events = $events;
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->walk = new WorkflowWalk($this->graph);
        $this->journal = $journal ?: new RunJournal();
        $this->steps = new WorkflowStep($actions, $actors, $users);
        $this->notices = new RunNotices($requests, $runEvents);
        $this->guard = new LoopGuard();
    }

    /**
     * {@inheritdoc}
     */
    public function start($workflowId, $triggerNodeId, array $payload)
    {
        $refusal = $this->guard->refusal($workflowId, $payload);
        if ($refusal !== null) {
            $this->log('info', "Workflow {$workflowId} not started: {$refusal}.");
            return;
        }

        $workflow = $this->graph->workflow($workflowId);
        if ($workflow === null || $workflow['status'] !== WorkflowStatus::ACTIVE) {
            return;
        }

        $resource = isset($payload['resource']) && is_array($payload['resource']) ? $payload['resource'] : [];
        try {
            $runId = $this->journal->start([
                'workflowId' => $workflow['id'],
                'workflowVersion' => $workflow['version'],
                'triggerNodeId' => $triggerNodeId,
                'eventName' => isset($payload['eventName']) ? $payload['eventName'] : null,
                'eventId' => isset($payload['eventId']) ? $payload['eventId'] : null,
                'entityType' => isset($resource['type']) ? $resource['type'] : null,
                'entityId' => isset($resource['id']) ? $resource['id'] : null,
                'projectId' => isset($payload['projectId']) ? $payload['projectId'] : null,
                'parentRunId' => LoopGuard::parentRunId($payload),
                'depth' => LoopGuard::depth($payload),
                'inputs' => $payload,
            ]);
        } catch (\Throwable $exception) {
            // A run that cannot be journaled is not started, and the caller
            // (an event or the scheduler) goes on with the other workflows.
            $this->log('error', "Workflow {$workflowId} not started: the journal failed: {$exception->getMessage()}");
            return;
        }
        $context = new RunContext(
            $runId,
            ['id' => $workflow['id'], 'name' => $workflow['name'], 'version' => $workflow['version']],
            $workflow['ownerId'] ?: $workflow['createdUser'],
            $payload
        );

        $this->carryOn($context, function () use ($triggerNodeId, $context) {
            return $this->walk((string) $triggerNodeId, $context, 1);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function resume($stepId, $port, array $outputs)
    {
        try {
            $waiting = $this->journal->waitingStep($stepId);
        } catch (\Throwable $exception) {
            // The answer is saved with the actor step already; the caller's write must not fail.
            $this->log('error', "Workflow step {$stepId} could not be resumed: {$exception->getMessage()}");
            return;
        }
        if ($waiting === null) {
            $this->log('info', "Workflow step {$stepId} is not waiting; its answer is ignored.");
            return;
        }
        $run = $waiting['run'];
        $step = $waiting['step'];

        $payload = json_decode((string) $run['inputs'], true);
        $payload = is_array($payload) ? $payload : [];
        $payload['step'] = $outputs;
        $workflow = $this->graph->workflow($run['workflowId']);
        $context = new RunContext(
            $run['id'],
            [
                'id' => $run['workflowId'],
                'name' => $workflow === null ? null : $workflow['name'],
                'version' => (int) $run['workflowVersion'],
            ],
            $workflow === null ? '' : ($workflow['ownerId'] ?: $workflow['createdUser']),
            $payload
        );

        try {
            $answered = $this->journal->answer($step['id'], $port, $outputs);
        } catch (\Throwable $exception) {
            $this->log('error', "Workflow step {$stepId} could not be answered: {$exception->getMessage()}");
            return;
        }
        if (!$answered) {
            // Another answer took the step first.
            return;
        }
        $this->carryOn($context, function () use ($workflow, $step, $port, $context) {
            if ($workflow === null || $workflow['status'] !== WorkflowStatus::ACTIVE) {
                return [RunStatus::FAILED, 'The workflow is no longer active.'];
            }
            $nodeId = $this->walk->next($context->workflow['id'], $step['nodeId'], $port);
            if ($nodeId === null) {
                return [RunStatus::COMPLETED, null];
            }

            return $this->walk(
                $nodeId,
                $context,
                $this->journal->lastSequence($context->runId) + 1
            );
        });
    }

    /**
     * Takes the run's next steps and records where they leave it.
     *
     * @param  RunContext $context
     * @param  callable   $steps Returns [run status, error].
     * @return void
     */
    private function carryOn(RunContext $context, callable $steps)
    {
        try {
            list($status, $error) = $steps();
        } catch (\Throwable $exception) {
            // A step the journal could not record must not leave the run running.
            list($status, $error) = [RunStatus::FAILED, $exception->getMessage()];
        }
        try {
            $this->journal->finish($context->runId, $status, $error);
        } catch (\Throwable $exception) {
            $this->log(
                'error',
                "Workflow {$context->workflow['id']} run {$context->runId} could not be finished in the journal: "
                . $exception->getMessage()
            );
        }
        $this->notices->told($context, $status);
    }

    /**
     * Takes the steps from a node on, carrying each one out and journaling it.
     *
     * @param  string     $nodeId
     * @param  RunContext $context
     * @param  int        $first   The sequence number of the first step.
     * @return array [run status, error]
     */
    private function walk($nodeId, RunContext $context, $first)
    {
        return $this->walk->from($context->workflow['id'], $nodeId, $first, function (array $node, $sequence) use ($context) {
            $step = $this->steps->take($node, $context, $sequence);
            try {
                $this->journal->step($context->runId, $step);
            } finally {
                // The step's changes are saved already, so their events go out
                // even when the journal cannot record the step.
                $this->raiseChanges($context);
            }

            return $step;
        });
    }

    /**
     * Raises the events of the records the last step changed. A failure
     * here does not fail the run.
     *
     * @param  RunContext $context
     * @return void
     */
    private function raiseChanges(RunContext $context)
    {
        foreach ($context->takeChanges() as list($record, $on)) {
            if ($this->events === null) {
                continue;
            }
            try {
                $this->events->changed($record, $on, $this->guard->carried($context));
            } catch (\Throwable $e) {
                $this->log('error', 'Workflow change events failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param  string $level
     * @param  string $message
     * @return void
     */
    private function log($level, $message)
    {
        global $logger;

        if ($logger) {
            $logger->$level($message);
        }
    }
}
