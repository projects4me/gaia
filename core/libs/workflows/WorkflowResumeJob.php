<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Resumes a waiting run once its actor step has an answer, inside the job's
 * transaction (Runtime D-008): it records the answer on the step, sets the
 * run running and queues the step after the answered port as a workflow.step
 * job, or ends the run when the port leads nowhere. All of it commits with the
 * job or rolls back with it.
 *
 * A job is the payload {stepId, port, outputs}, keyed by the step id. A step
 * that no longer waits (answered already, or its run is gone or not waiting)
 * is left alone, so a job run again does nothing. The step after the port is
 * read from the Workflowversion the run is pinned to (PP-015), so a run waiting
 * while its workflow is published again or disabled goes on as it started.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowResumeJob
{
    /**
     * The job kind of a resume.
     */
    public const KIND = 'workflow.resume';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var WorkflowStepQueue
     */
    private $steps;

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
     * @param AdapterInterface         $db      The connection of the job's transaction (Gaia's shared `db`).
     * @param JobQueue                 $jobs    Queues on the same connection.
     * @param WorkflowGraphReader|null $graph
     * @param RunJournal|null          $journal
     * @param WorkflowGraphSource|null $versions The graphs of the versions runs are pinned to.
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?WorkflowGraphReader $graph = null,
        ?RunJournal $journal = null,
        ?WorkflowGraphSource $versions = null
    ) {
        $this->db = $db;
        $this->steps = new WorkflowStepQueue($jobs);
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->walk = new WorkflowWalk($versions ?: new WorkflowVersionGraph());
        $this->journal = $journal ?: new RunJournal();
    }

    /**
     * Answers the step and takes the run on from the port.
     *
     * @param  array       $payload     stepId, port, outputs.
     * @param  string|null $traceparent Carried to the next step's job.
     * @return array|null [RunContext, run status] for RunNotices once the job commits; null when the step no longer
     *                    waits and nothing was done.
     * @throws NonRetryableJobError When the payload is out of shape.
     */
    public function take(array $payload, $traceparent = null)
    {
        list($stepId, $port, $outputs) = self::parsed($payload);

        $waiting = $this->journal->waitingStep($stepId);
        if ($waiting === null || !$this->lockWaitingRun($waiting['run']['id'])) {
            return null;
        }
        if (!$this->journal->answer($stepId, $port, $outputs)) {
            return null;
        }

        $run = $waiting['run'];
        $step = $waiting['step'];
        $workflow = $this->graph->workflow($run['workflowId']);
        $inputs = json_decode((string) $run['inputs'], true);
        $inputs = is_array($inputs) ? $inputs : [];
        $inputs['step'] = $outputs;
        $context = RunContext::forRun($run, $workflow, $inputs);

        $versionId = (string) ($run['workflowVersionId'] ?? '');
        if ($versionId === '') {
            return $this->finish($context, RunStatus::FAILED, RunRefusals::NOT_PINNED);
        }
        if ($workflow === null) {
            return $this->finish($context, RunStatus::FAILED, RunRefusals::WORKFLOW_GONE);
        }
        $next = $this->walk->next($versionId, $step['nodeId'], $port);
        if ($next === null) {
            return $this->finish($context, RunStatus::COMPLETED);
        }
        $node = $this->walk->node($versionId, $next);
        if ($node === null) {
            return $this->finish($context, RunStatus::FAILED, "Node {$next} is not in the workflow.");
        }
        $sequence = $this->journal->lastSequence($run['id']) + 1;
        try {
            $this->steps->queue($node['kind'], $run['id'], $next, $sequence, $sequence, $traceparent);
        } catch (\InvalidArgumentException $unknown) {
            return $this->finish($context, RunStatus::FAILED, $unknown->getMessage());
        }

        return [$context, RunStatus::RUNNING];
    }

    /**
     * Locks the run's row for this job's transaction, so a resume and a
     * recovery of the run take turns; false when it no longer waits.
     *
     * @param  string $runId
     * @return bool
     */
    private function lockWaitingRun($runId)
    {
        $status = $this->db->fetchColumn(
            'SELECT status FROM workflow_runs WHERE id = ? AND deleted = false FOR UPDATE',
            [(string) $runId]
        );

        return $status === RunStatus::WAITING;
    }

    /**
     * @param  RunContext  $context
     * @param  string      $status
     * @param  string|null $error
     * @return array [RunContext, run status]
     */
    private function finish(RunContext $context, $status, $error = null)
    {
        $this->journal->finish($context->runId, $status, $error);

        return [$context, $status];
    }

    /**
     * @param  array $payload
     * @return array [stepId, port, outputs]
     * @throws NonRetryableJobError
     */
    private static function parsed(array $payload)
    {
        $stepId = isset($payload['stepId']) && is_scalar($payload['stepId']) ? (string) $payload['stepId'] : '';
        $port = isset($payload['port']) && is_scalar($payload['port']) ? (string) $payload['port'] : '';
        $outputs = isset($payload['outputs']) && is_array($payload['outputs']) ? $payload['outputs'] : [];
        if ($stepId === '' || $port === '') {
            throw new NonRetryableJobError('A workflow.resume job needs a stepId and a port.');
        }

        return [$stepId, $port, $outputs];
    }
}
