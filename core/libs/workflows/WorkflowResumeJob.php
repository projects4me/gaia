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
 * job for the step's token (RunTokens), or ends the token when the port leads
 * nowhere, the run then standing where its tokens put it (completed when none
 * remains). The next step's sequence is handed out from the run's counter
 * (RunSequence). All of it commits with the job or rolls back with it.
 *
 * A connector action's call that failed resumes its step with a failure instead (Workflows D-015): the step is
 * journaled failed with the failure's class and message, and goes on by its `error:<class>` edge, else its `error`
 * edge, as a step that fails when taken does (WorkflowStepJob, Workflows D-008); with neither, its token's branch fails
 * and the run compensates or fails.
 *
 * A job is the payload {stepId, port, outputs} or {stepId, failure: {class, message}}, keyed by the step id. A step
 * that no longer waits (answered already, its token no longer waits, or its run is gone or ended)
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
     * The payload key of a failure the step is resumed with: {class, message} (Workflows D-015).
     */
    public const FAILURE = 'failure';

    /**
     * The payload key of the time (ms) a connector step's call took, recorded on the step (Workflows D-013).
     */
    public const EXTERNAL_MS = 'externalMs';

    /**
     * @var RunCompensation
     */
    private $compensation;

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
     * @var RunTokens
     */
    private $tokens;

    /**
     * @var RunSequence
     */
    private $sequences;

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
        $this->tokens = new RunTokens($db);
        $this->sequences = new RunSequence($db);
        $this->compensation = new RunCompensation($db, $this->walk, $this->tokens, $this->sequences, $this->steps);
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
        list($stepId, $port, $outputs, $failure) = self::parsed($payload);
        $externalMs = isset($payload[self::EXTERNAL_MS]) && is_numeric($payload[self::EXTERNAL_MS])
            ? max(0, (int) $payload[self::EXTERNAL_MS]) : null;

        $waiting = $this->journal->waitingStep($stepId);
        if ($waiting === null || !$this->lockLiveRun($waiting['run']['id'])) {
            return null;
        }
        $run = $waiting['run'];
        $step = $waiting['step'];
        // The token is checked before the answer, so a refused resume writes nothing. A run with no live token (one
        // started before tokens) is adopted after the answer: adopting stamps the run's steps.
        $found = $this->tokens->find($run['id'], $step['tokenId'] ?? null);
        $named = ($step['tokenId'] ?? '') !== '';
        if (($found === null && $named) || ($found !== null && $found['status'] !== TokenStatus::WAITING)) {
            return null;
        }
        $versionId = (string) ($run['workflowVersionId'] ?? '');
        if ($failure !== null) {
            $port = $versionId === '' ? null : $this->errorPort($versionId, $step['nodeId'], $failure['class']);
            if (!$this->journal->failWaiting($stepId, $port, $failure['class'], $failure['message'], $externalMs)) {
                return null;
            }
        } elseif (!$this->journal->answer($stepId, $port, $outputs, $externalMs)) {
            return null;
        }
        $token = $this->tokens->adopt($run['id'], $step['tokenId'] ?? null, $step['nodeId'], TokenStatus::WAITING);
        if ($token === null || $token['status'] !== TokenStatus::WAITING) {
            return null;
        }

        $workflow = $this->graph->workflow($run['workflowId']);
        $inputs = json_decode((string) $run['inputs'], true);
        $inputs = is_array($inputs) ? $inputs : [];
        if ($failure === null) {
            $inputs['step'] = $outputs;
        }
        $context = RunContext::forRun($run, $workflow, $inputs);

        if ($versionId === '') {
            return $this->fail($context, RunRefusals::NOT_PINNED, $token['id']);
        }
        if ($workflow === null) {
            return $this->fail($context, RunRefusals::WORKFLOW_GONE, $token['id']);
        }
        if ($failure !== null && $port === null) {
            return $this->compensateOrFail($context, $versionId, $failure['message'], $token['id'], $traceparent);
        }
        $next = $this->walk->next($versionId, $step['nodeId'], $port);
        if ($next === null) {
            $this->tokens->end($token['id']);

            return $this->finish($context, $this->tokens->runStatus($run['id']));
        }
        $node = $this->walk->node($versionId, $next);
        if ($node === null) {
            return $this->fail($context, "Node {$next} is not in the workflow.", $token['id']);
        }
        $sequence = $this->sequences->next($run['id']);
        try {
            $this->steps->queue($node['kind'], $run['id'], $next, $sequence, $sequence, $traceparent, $token['id'], $node['config']);
        } catch (\InvalidArgumentException $unknown) {
            return $this->fail($context, $unknown->getMessage(), $token['id']);
        }
        $this->tokens->move($token['id'], $next, TokenStatus::ACTIVE);

        return [$context, RunStatus::RUNNING];
    }

    /**
     * Locks the run's row for this job's transaction, so a resume, the run's
     * step jobs and a recovery of the run take turns; false when it ended (a
     * run with a waiting token is waiting, or running while another token is active).
     *
     * @param  string $runId
     * @return bool
     */
    private function lockLiveRun($runId)
    {
        $status = $this->db->fetchColumn(
            'SELECT status FROM workflow_runs WHERE id = ? AND deleted = false FOR UPDATE',
            [(string) $runId]
        );

        return $status === RunStatus::WAITING || $status === RunStatus::RUNNING;
    }

    /**
     * The error port a failure of this class takes from the node: its class's port when it has an edge, else the
     * catch-all's; null when neither has one (as WorkflowStepJob routes a step that fails when taken).
     *
     * @param  string $versionId
     * @param  string $nodeId
     * @param  string $class
     * @return string|null
     */
    private function errorPort($versionId, $nodeId, $class)
    {
        foreach (ErrorPorts::forClass($class) as $port) {
            if ($this->walk->next($versionId, $nodeId, $port) !== null) {
                return $port;
            }
        }

        return null;
    }

    /**
     * A failure no error port catches: the resumed token's branch fails, and the run compensates when one of its
     * completed steps has a compensation path, else it fails (Workflows D-008, D-009).
     *
     * @param  RunContext  $context
     * @param  string      $versionId
     * @param  string      $error
     * @param  string      $tokenId
     * @param  string|null $traceparent
     * @return array [RunContext, run status]
     */
    private function compensateOrFail(RunContext $context, $versionId, $error, $tokenId, $traceparent)
    {
        $this->tokens->failBranch($context->runId, $tokenId);
        $compensating = $this->compensation->startNext(
            $context->runId,
            $versionId,
            RunCompensation::ALL_STEPS,
            $traceparent
        );

        return $this->finish($context, $compensating ? RunStatus::COMPENSATING : RunStatus::FAILED, $error);
    }

    /**
     * Fails the run: the resumed token fails and its siblings are cancelled.
     *
     * @param  RunContext $context
     * @param  string     $error
     * @param  string     $tokenId
     * @return array [RunContext, run status]
     */
    private function fail(RunContext $context, $error, $tokenId)
    {
        $this->tokens->failBranch($context->runId, $tokenId);

        return $this->finish($context, RunStatus::FAILED, $error);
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
     * @return array [stepId, port ('' with a failure), outputs, failure (null when none)]
     * @throws NonRetryableJobError
     */
    private static function parsed(array $payload)
    {
        $stepId = isset($payload['stepId']) && is_scalar($payload['stepId']) ? (string) $payload['stepId'] : '';
        $port = isset($payload['port']) && is_scalar($payload['port']) ? (string) $payload['port'] : '';
        $outputs = isset($payload['outputs']) && is_array($payload['outputs']) ? $payload['outputs'] : [];
        $failure = self::failure($payload);
        if ($stepId === '' || ($port === '' && $failure === null)) {
            throw new NonRetryableJobError('A workflow.resume job needs a stepId and a port or a failure.');
        }

        return [$stepId, $port, $outputs, $failure];
    }

    /**
     * The failure the payload resumes the step with: its class (one of ErrorPorts::CLASSES, any other counting as
     * retryable) and message; null when it names none.
     *
     * @param  array $payload
     * @return array|null class, message
     */
    private static function failure(array $payload)
    {
        $failure = $payload[self::FAILURE] ?? null;
        if (!is_array($failure)) {
            return null;
        }
        $class = isset($failure['class']) && is_string($failure['class']) ? $failure['class'] : '';
        $class = in_array($class, ErrorPorts::CLASSES, true) ? $class : ErrorPorts::RETRYABLE;

        return [
            'class' => $class,
            'message' => isset($failure['message']) && is_scalar($failure['message']) && $failure['message'] !== ''
                ? (string) $failure['message'] : "The step failed ({$class}).",
        ];
    }
}
