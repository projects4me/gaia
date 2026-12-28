<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Takes one step of a durable run, inside the job's transaction (PP-003,
 * Runtime D-007): the step's change, its journal row and the next step's job
 * (or where the run ends) are written together, so they commit with the job's
 * success or roll back with its failure.
 *
 * A job is the payload {runId, tokenId, nodeId, sequence, first}: the token it
 * advances (RunTokens; a job queued before tokens advances the run's live
 * token), the node to carry out, the step's sequence and the sequence its walk started at (1, or after an
 * actor's answer the step after it), which no longer bounds the walk: the whole run is bounded at
 * CascadeLimits::maxRunSteps() steps across its tokens, jobs, resumes and timers. Sequences are handed out
 * from the run's counter under its row lock (RunSequence), so they stay unique across tokens; a run's only live
 * token goes on at the sequence after its step's. The step key is
 * runId:sequence: a
 * job run again finds its step in the journal and goes on from it without
 * carrying the node out again. The run's context is rebuilt from its row and
 * the journal for each job. Every step is read from the Workflowversion the
 * run is pinned to (PP-015): a workflow disabled, or published again, while
 * the run is in flight does not change the run's path.
 *
 * The step's journal row carries its token. A step that waits leaves its token
 * waiting, a step whose port leads nowhere ends its token, any other moves it
 * on to the next node; the run then stands where its tokens put it
 * (RunTokens::runStatus): running while one is active, waiting while every
 * live token waits, completed when none remains. A job whose token is no
 * longer active does nothing.
 *
 * Parallel branches (Process Platform — Workflow and BPM engine §3.2): a parallel split's step ends its token and
 * opens one child token per branch, each with its step job, in this transaction. A token whose job is at a join
 * arrives there (RunJoin); once the join's mode is satisfied one new token takes the join's step and goes on by
 * `done`, and tokens arriving later are absorbed.
 *
 * A step that fails has the change it made before failing rolled back to a savepoint, so the journal row can still be
 * written. Error ports (Workflows D-008, ErrorPorts): a failure the runtime retries (class `retryable` or `timeout`)
 * while the job has attempts left is thrown as a RetryableJobError, rolling the whole step back for the runtime to
 * try again (Runtime D-003). Otherwise the step is journaled as failed, its class and message as outputs; when its
 * node has an edge from `error:<class>`, or else from `error`, the step records that port and its token goes on there,
 * and the step after it reads the failure as `error` (RunJournal::lastError). With no such edge the step fails the
 * run: its token fails and its sibling tokens are cancelled (RunTokens::failBranch). A failure to write (the journal,
 * the next job) throws, and the worker rolls the whole step back and retries the job.
 *
 * Compensation (Workflows D-009, RunCompensation): a step failure no error port catches puts the run in
 * `compensating` instead, when a completed action step of the run has a `compensate` edge: the compensation path of
 * the latest one runs as step jobs of a token of its own, and each compensation, once its token ends, starts the next
 * one before the step it undid. A compensation step reads the step it undoes as `compensated` (its outputs); it takes
 * no error port and is not counted against the run's step limit. A failing compensation step is journaled, its token
 * fails and the next compensation goes on. With none left the run is failed with the error that started it.
 *
 * A 'Run agent' step that leaves the run waiting queues an agent.step job (AgentStepQueue) and its claim and
 * finish deadline timers (AgentStepTimers) in the same transaction; the job publishes the request to the agent's
 * runtime, the timers time the step out when it is still waiting at its deadlines. A timer step that leaves the run
 * waiting queues its workflow.timer job due at the step's dueAt (WorkflowTimerJobs) in the same transaction; the
 * timer resumes the run by the step's `done` port (TimerStepFiring). A sub-process step that leaves the run waiting
 * launches the run it calls (RunLauncher) in the same transaction and records its id as the step's `call.runId`; that
 * run's end resumes the step (SubProcessReturn, Workflows D-011). A loop-over step launches its first child runs the
 * same way; each child's end launches the next (LoopProgress, Workflows D-012). A connector action step that leaves the
 * run waiting queues its integration.execute job in the same transaction; the job's result resumes the step
 * (ConnectorStepResumer, Workflows D-015).
 *
 * The records a step creates or changes are written to the outbox through
 * WorkflowChangeEvents in the same transaction, with the run as their origin,
 * so the runs they trigger start as runs of their own (child runs, LoopGuard).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStepJob
{
    /**
     * The job kind of a workflow step.
     */
    public const KIND = EventRunStarter::STEP_KIND;

    /**
     * The savepoint a step's change is rolled back to when the step fails.
     */
    private const SAVEPOINT = 'workflow_step';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var WorkflowStepQueue
     */
    private $jobs;

    /**
     * @var JobQueue Queues a connector action's integration.execute call
     */
    private $queue;

    /**
     * @var AgentStepQueue
     */
    private $agentJobs;

    /**
     * @var AgentStepTimers
     */
    private $agentTimers;

    /**
     * @var WorkflowTimerJobs
     */
    private $timers;

    /**
     * @var WorkflowStep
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
     * @var WorkflowChangeEvents|null
     */
    private $events;

    /**
     * @var LoopGuard
     */
    private $guard;

    /**
     * @var RunTokens
     */
    private $tokens;

    /**
     * @var RunSequence
     */
    private $sequences;

    /**
     * @var RunJoin
     */
    private $joins;

    /**
     * @var RunCompensation
     */
    private $compensation;

    /**
     * @var RunLauncher
     */
    private $launcher;

    /**
     * @param AdapterInterface          $db      The connection of the job's transaction (Gaia's shared `db`).
     * @param JobQueue                  $jobs    Queues on the same connection.
     * @param WorkflowStep|null         $steps
     * @param WorkflowGraphReader|null  $graph
     * @param RunJournal|null           $journal
     * @param WorkflowChangeEvents|null $events   Writes the events of a step's changes; none when null.
     * @param WorkflowGraphSource|null  $versions The graphs of the versions runs are pinned to.
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?WorkflowStep $steps = null,
        ?WorkflowGraphReader $graph = null,
        ?RunJournal $journal = null,
        ?WorkflowChangeEvents $events = null,
        ?WorkflowGraphSource $versions = null
    ) {
        $this->db = $db;
        $this->queue = $jobs;
        $this->jobs = new WorkflowStepQueue($jobs);
        $this->agentJobs = new AgentStepQueue($jobs);
        $this->agentTimers = new AgentStepTimers($jobs);
        $this->timers = new WorkflowTimerJobs($jobs);
        $this->steps = $steps ?: new WorkflowStep();
        $this->graph = $graph ?: new WorkflowGraphReader();
        $versions = $versions ?: new WorkflowVersionGraph();
        $this->walk = new WorkflowWalk($versions);
        $this->launcher = new RunLauncher($db, $jobs, new SubProcessPins(
            $this->graph,
            $versions instanceof WorkflowVersionGraph ? $versions : null
        ));
        // A loop's child run that ends here starts the loop's next child with this launcher (LoopProgress).
        $this->journal = $journal
            ?: new RunJournal(new SubProcessReturn(null, null, new LoopProgress($db, $this->launcher)));
        $this->events = $events;
        $this->guard = new LoopGuard();
        $this->tokens = new RunTokens($db);
        $this->sequences = new RunSequence($db);
        $this->joins = new RunJoin($this->tokens, $this->journal);
        $this->compensation = new RunCompensation($db, $this->walk, $this->tokens, $this->sequences, $this->jobs);
    }

    /**
     * Takes the job's step and records where it leaves the run.
     *
     * @param  array       $payload     runId, tokenId (the run's live token when missing), nodeId, sequence, first
     *                                  (1 when missing).
     * @param  string|null $traceparent Carried to the next step's job.
     * @param  bool        $retriesLeft Whether the job has attempts left: a step failing with a class the runtime
     *                                  retries then throws instead of failing or taking an error port.
     * @return array|null [RunContext, run status] for RunNotices once the job commits; null when the run was not
     *                    running or compensating (it ended, waits or is gone) or the token is not active, and nothing
     *                    was done.
     * @throws NonRetryableJobError When the payload is out of shape.
     * @throws RetryableJobError When the step failed with a retried class and the job has attempts left.
     */
    public function take(array $payload, $traceparent = null, $retriesLeft = false)
    {
        list($runId, $tokenId, $nodeId, $sequence, $first) = self::parsed($payload);

        $run = $this->lockedRun($runId);
        if ($run === null || !in_array($run['status'], [RunStatus::RUNNING, RunStatus::COMPENSATING], true)) {
            return null;
        }
        $token = $this->tokens->adopt($runId, $tokenId, $nodeId);
        if ($token === null || $token['status'] !== TokenStatus::ACTIVE) {
            return null;
        }
        $workflow = $this->graph->workflow($run['workflowId']);
        $versionId = (string) ($run['workflowVersionId'] ?? '');
        $compensation = $run['status'] === RunStatus::COMPENSATING
            ? $this->compensation($run, $versionId, $token['id'], $nodeId, $traceparent)
            : null;
        $context = $this->context($run, $workflow, $sequence, $token['id'], $compensation);
        if ($versionId === '') {
            return $this->stop($context, RunRefusals::NOT_PINNED, $token['id'], $compensation);
        }

        $step = $this->journal->stepAt($runId, $sequence);
        if ($step === null) {
            $node = $this->walk->node($versionId, $nodeId);
            // A compensation is bounded by the steps it undoes, so the run's step limit does not stop it.
            $refusal = $this->refusal($workflow, $node, $nodeId, $compensation === null ? $sequence : 0);
            if ($refusal !== null) {
                return $this->stop($context, $refusal, $token['id'], $compensation);
            }
            if (NodeKindCatalog::joins($node['category'], $node['kind'])) {
                $incoming = $this->walk->incoming($versionId, $nodeId);
                $token = $this->joins->arrive($runId, $node, $incoming, $token, $sequence);
                if ($token === null) {
                    return $this->finish($context, $this->tokens->runStatus($runId));
                }
            }
            $step = $this->carryOut($node, $context, $sequence, $traceparent);
            if ($step['status'] === RunStatus::FAILED) {
                $class = (string) ($step['outputs']['class'] ?? ErrorPorts::RETRYABLE);
                if ($retriesLeft && ErrorPorts::retried($class)) {
                    throw new RetryableJobError((string) $step['error']);
                }
                $step['port'] = $compensation === null ? $this->errorPort($versionId, $step['nodeId'], $class) : null;
            }
            $step['tokenId'] = $token['id'];
            $this->journal->step($runId, $step);
        }

        if ($step['status'] === RunStatus::FAILED && ($step['port'] === null || $step['port'] === '')) {
            return $compensation === null
                ? $this->compensateOrFail($context, $versionId, $step['error'], $token['id'], $traceparent)
                : $this->compensationEnded($context, $token['id'], TokenStatus::FAILED, $compensation);
        }
        if ($step['status'] === RunStatus::WAITING) {
            $this->tokens->move($token['id'], $step['nodeId'], TokenStatus::WAITING);

            return $this->finish($context, $this->tokens->runStatus($runId));
        }
        if (NodeKindCatalog::fansOut($step['category'], $step['kind'])) {
            return $this->split($context, $versionId, $step, $token['id'], $first, $traceparent);
        }
        $next = $step['port'] === null || $step['port'] === ''
            ? null
            : $this->walk->next($versionId, $step['nodeId'], $step['port']);
        if ($next === null && $compensation !== null) {
            return $this->compensationEnded($context, $token['id'], TokenStatus::DONE, $compensation);
        }
        if ($next === null) {
            $this->tokens->end($token['id']);

            return $this->finish($context, $this->tokens->runStatus($runId));
        }
        $node = $this->walk->node($versionId, $next);
        if ($node === null) {
            return $this->stop($context, "Node {$next} is not in the workflow.", $token['id'], $compensation);
        }
        $nextSequence = $this->tokens->liveCount($runId) > 1
            ? $this->sequences->next($runId)
            : $this->sequences->after($runId, $sequence, $token['id']);
        try {
            $this->jobs->queue(
                $node['kind'],
                $runId,
                $next,
                $nextSequence,
                $first,
                $traceparent,
                $token['id'],
                $node['config']
            );
        } catch (\InvalidArgumentException $unknown) {
            return $this->stop($context, $unknown->getMessage(), $token['id'], $compensation);
        }
        $this->tokens->move($token['id'], $next, TokenStatus::ACTIVE);

        return [$context, $compensation === null ? RunStatus::RUNNING : RunStatus::COMPENSATING];
    }

    /**
     * What a step of a compensating run needs: the version, the sequence of the step its token undoes (0 when none
     * is found, so no compensation follows), the error that started the compensation and the undone step's outputs.
     *
     * @param  array       $run
     * @param  string      $versionId
     * @param  string      $tokenId
     * @param  string      $nodeId
     * @param  string|null $traceparent
     * @return array versionId, before, error, outputs, traceparent
     */
    private function compensation(array $run, $versionId, $tokenId, $nodeId, $traceparent)
    {
        $undone = $versionId === ''
            ? null
            : $this->compensation->compensatedStep($run['id'], $versionId, $tokenId, $nodeId);
        $outputs = $undone === null ? null : json_decode((string) $undone['outputs'], true);

        return [
            'versionId' => $versionId,
            'before' => $undone === null ? 0 : (int) $undone['sequence'],
            'error' => $run['error'],
            'outputs' => is_array($outputs) ? $outputs : [],
            'traceparent' => $traceparent,
        ];
    }

    /**
     * A failure no error port catches: the token's branch fails, and the run compensates when one of its completed
     * steps has a compensation path, else it fails.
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
     * A compensation ended (its path reached end, or a step of it failed): its token ends so, and the next
     * compensation starts; with none left the run fails with the error that started the compensation.
     *
     * @param  RunContext $context
     * @param  string     $tokenId
     * @param  string     $tokenStatus TokenStatus::DONE or FAILED.
     * @param  array      $compensation
     * @return array [RunContext, run status]
     */
    private function compensationEnded(RunContext $context, $tokenId, $tokenStatus, array $compensation)
    {
        $this->tokens->end($tokenId, $tokenStatus);
        if ($compensation['before'] > 0 && $this->compensation->startNext(
            $context->runId,
            $compensation['versionId'],
            $compensation['before'],
            $compensation['traceparent']
        )) {
            return $this->finish($context, RunStatus::COMPENSATING, $compensation['error']);
        }
        $this->tokens->endAll($context->runId, TokenStatus::FAILED);

        return $this->finish($context, RunStatus::FAILED, $compensation['error']);
    }

    /**
     * Stops the step's token on an error that is not the step's own (a refusal, a node or kind the graph cannot run):
     * a compensation ends failed and the next goes on; any other step fails the run.
     *
     * @param  RunContext  $context
     * @param  string      $error
     * @param  string      $tokenId
     * @param  array|null  $compensation Null when the run is not compensating.
     * @return array [RunContext, run status]
     */
    private function stop(RunContext $context, $error, $tokenId, $compensation)
    {
        if ($compensation === null) {
            return $this->fail($context, $error, $tokenId);
        }

        return $this->compensationEnded($context, $tokenId, TokenStatus::FAILED, $compensation);
    }

    /**
     * Splits the token into the split's branches: the token is done, and each node the split's port leads to gets a
     * child token and its step job.
     *
     * @param  RunContext  $context
     * @param  string      $versionId
     * @param  array       $step        The split's step.
     * @param  string      $tokenId     The split's token.
     * @param  int         $first
     * @param  string|null $traceparent
     * @return array [RunContext, run status]
     */
    private function split(RunContext $context, $versionId, array $step, $tokenId, $first, $traceparent)
    {
        $runId = $context->runId;
        $this->tokens->end($tokenId);
        foreach ($this->walk->targets($versionId, $step['nodeId'], (string) $step['port']) as $target) {
            $node = $this->walk->node($versionId, $target);
            if ($node === null) {
                return $this->fail($context, "Node {$target} is not in the workflow.", $tokenId);
            }
            $child = $this->tokens->open($runId, $target, TokenStatus::ACTIVE, $tokenId);
            try {
                $this->jobs->queue(
                    $node['kind'],
                    $runId,
                    $target,
                    $this->sequences->next($runId),
                    $first,
                    $traceparent,
                    $child,
                    $node['config']
                );
            } catch (\InvalidArgumentException $unknown) {
                return $this->fail($context, $unknown->getMessage(), $tokenId);
            }
        }

        return $this->finish($context, $this->tokens->runStatus($runId));
    }

    /**
     * The error port a failure of this class takes from the node: its class's port when it has an edge, else the
     * catch-all's; null when neither has one.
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
     * Why the step is not taken, failing the run; null when it is. A workflow
     * disabled since the run started does not stop it: disabling stops new
     * runs only, and cancelling a run is the admin's own action.
     *
     * @param  array|null $workflow
     * @param  array|null $node
     * @param  string     $nodeId
     * @param  int        $sequence The step's sequence, counted against the run's step limit (0: not counted).
     * @return string|null
     */
    private function refusal($workflow, $node, $nodeId, $sequence)
    {
        if ($workflow === null) {
            return RunRefusals::WORKFLOW_GONE;
        }
        if ($sequence > CascadeLimits::maxRunSteps()) {
            return 'The run took more than ' . CascadeLimits::maxRunSteps() . ' steps.';
        }
        if ($node === null) {
            return "Node {$nodeId} is not in the workflow.";
        }

        return null;
    }

    /**
     * Carries the node out, rolling its change back when the step fails.
     *
     * @param  array      $node
     * @param  RunContext $context
     * @param  int        $sequence
     * @param  string|null $traceparent Carried to the agent step's job.
     * @return array The step.
     */
    private function carryOut(array $node, RunContext $context, $sequence, $traceparent = null)
    {
        $this->db->execute('SAVEPOINT ' . self::SAVEPOINT);
        $step = $this->steps->take($node, $context, $sequence);
        if ($step['status'] === RunStatus::FAILED) {
            $this->db->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            // A failed run tells no agent, calls no workflow, and its rolled-back changes raise nothing.
            $context->takeAgentRequests();
            $context->takeCalls();
            $context->takeConnectorCalls();
            $context->takeChanges();
        }
        $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        $this->writeChanges($context);
        // A run that waits for an agent has its request queued on the agent lane and its deadline timers queued,
        // in this transaction.
        $requests = $context->takeAgentRequests();
        $deadlines = $context->takeDeadlines();
        $calls = $context->takeCalls();
        $connectorCalls = $context->takeConnectorCalls();
        if ($step['status'] === RunStatus::WAITING) {
            // A connector action's call is queued with the wait, so its result finds the step waiting (Workflows
            // D-015); it is keyed apart from the step's resume job, which the step id keys.
            foreach ($connectorCalls as $request) {
                $this->queue->enqueue(IntegrationExecuteJob::newJob($request, [
                    'runId' => $context->runId,
                    'workspaceId' => $context->workflow['workspaceId'] ?? null,
                    'idempotencyKey' => ConnectorAction::jobKey((string) $request->stepId()),
                    'traceparent' => $traceparent,
                ]));
            }
            // A sub-process's called run is launched with the wait, so its end finds the step waiting.
            foreach ($calls as $call) {
                $runId = $this->launcher->call($call, $traceparent);
                // A loop's child runs are found by their parent run (LoopOver); a sub-process records its one.
                if (isset($step['outputs'][SubProcessCall::KEY])) {
                    $step['outputs'][SubProcessCall::KEY]['runId'] = $runId;
                }
            }
            foreach ($requests as $request) {
                $this->agentJobs->queue($request, $traceparent);
                $this->agentTimers->queue($request);
            }
            foreach ($deadlines as $deadline) {
                $this->agentTimers->queueFinish($deadline);
            }
            if ($step['category'] === NodeKindCatalog::TIMER) {
                $this->timers->queue($context->runId, $step['id'], $step['outputs']['dueAt']);
            }
        }

        return $step;
    }

    /**
     * Writes the events of the records the step changed to the outbox, with the
     * run as their origin. A failure throws, so the job rolls the step back.
     *
     * @param  RunContext $context
     * @return void
     */
    private function writeChanges(RunContext $context)
    {
        foreach ($context->takeChanges() as list($record, $on)) {
            if ($this->events !== null) {
                $this->events->changed($record, $on, $this->guard->origin($context));
            }
        }
    }

    /**
     * Fails the run: the failing token fails and the others are cancelled (every token fails when none is named).
     *
     * @param  RunContext  $context
     * @param  string      $error
     * @param  string|null $tokenId The token whose step failed.
     * @return array [RunContext, run status]
     */
    private function fail(RunContext $context, $error, $tokenId = null)
    {
        if ($tokenId === null) {
            $this->tokens->endAll($context->runId, TokenStatus::FAILED);
        } else {
            $this->tokens->failBranch($context->runId, $tokenId);
        }

        return $this->finish($context, RunStatus::FAILED, $error);
    }

    /**
     * Records where the run ends, or that it waits.
     *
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
     * The run's row, locked for this job's transaction so two jobs of one run
     * take their steps one after the other.
     *
     * @param  string $runId
     * @return array|null
     */
    private function lockedRun($runId)
    {
        $row = $this->db->fetchOne(
            'SELECT id, "workflowId", "workflowVersion", "workflowVersionId", status, error, inputs, pins, vars, "actingUserId",'
            . ' "entityType", "entityId" FROM workflow_runs'
            . ' WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [(string) $runId]
        );

        return $row ?: null;
    }

    /**
     * The run as its steps see it, from its row and the journal: its inputs,
     * after an actor's answer on the token's branch what the actor answered (`step`), and after a step on the
     * token's branch that took an error port its failure (`error`: class, message), and in a compensation the
     * outputs of the step it undoes (`compensated`).
     *
     * @param  array      $run
     * @param  array|null $workflow
     * @param  int        $sequence
     * @param  string     $tokenId
     * @param  array|null $compensation The run's compensation (see compensation()); null when not compensating.
     * @return RunContext
     */
    private function context(array $run, $workflow, $sequence, $tokenId, $compensation = null)
    {
        $payload = json_decode((string) $run['inputs'], true);
        $payload = is_array($payload) ? $payload : [];
        $answer = $this->journal->lastAnswer($run['id'], $sequence, $tokenId);
        if ($answer !== null) {
            $payload['step'] = $answer;
        }
        $error = $this->journal->lastError($run['id'], $sequence, $tokenId);
        if ($error !== null) {
            $payload['error'] = $error;
        }
        if ($compensation !== null) {
            $payload['compensated'] = $compensation['outputs'];
        }

        return RunContext::forRun($run, $workflow, $payload);
    }

    /**
     * @param  array $payload
     * @return array [runId, tokenId (null when missing), nodeId, sequence, first]
     * @throws NonRetryableJobError
     */
    private static function parsed(array $payload)
    {
        $runId = isset($payload['runId']) ? (string) $payload['runId'] : '';
        $tokenId = isset($payload['tokenId']) && is_scalar($payload['tokenId']) && $payload['tokenId'] !== ''
            ? (string) $payload['tokenId'] : null;
        $nodeId = isset($payload['nodeId']) ? (string) $payload['nodeId'] : '';
        $sequence = isset($payload['sequence']) ? (int) $payload['sequence'] : 0;
        $first = isset($payload['first']) ? (int) $payload['first'] : 1;
        if ($runId === '' || $nodeId === '' || $sequence < 1 || $first < 1 || $first > $sequence) {
            throw new NonRetryableJobError('A workflow.step job needs a runId, a nodeId and a sequence from 1.');
        }

        return [$runId, $tokenId, $nodeId, $sequence, $first];
    }
}
