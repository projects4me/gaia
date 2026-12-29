<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Clock\OverdueExpectations;
use Gaia\Libraries\Runtime\Handlers\AgentStepClaimTimeoutHandler;
use Gaia\Libraries\Runtime\Handlers\AgentStepFinishTimeoutHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowResumeHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowStepHandler;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NeedsAttentionJobError;
use Gaia\Libraries\Runtime\OutboxDispatcher;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ActorCatalog;
use Gaia\Libraries\Workflows\ActorSteps;
use Gaia\Libraries\Workflows\ActorStepTimeouts;
use Gaia\Libraries\Workflows\AgentStepTimers;
use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\CascadeLimits;
use Gaia\Libraries\Workflows\LoopGuard;
use Gaia\Libraries\Workflows\QueuedStepResumer;
use Gaia\Libraries\Workflows\RemoteRecordLinked;
use Gaia\Libraries\Workflows\RunCancellation;
use Gaia\Libraries\Workflows\RunJournal;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\RunNotices;
use Gaia\Libraries\Workflows\RunRefusals;
use Gaia\Libraries\Workflows\RunReplay;
use Gaia\Libraries\Workflows\RunReplayRefusal;
use Gaia\Libraries\Workflows\RunRetry;
use Gaia\Libraries\Workflows\RunRetryRefusal;
use Gaia\Libraries\Workflows\RunSequence;
use Gaia\Libraries\Workflows\LoopOver;
use Gaia\Libraries\Workflows\LoopProgress;
use Gaia\Libraries\Workflows\RunLauncher;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\RunTokenBackfill;
use Gaia\Libraries\Workflows\RunTokens;
use Gaia\Libraries\Workflows\StuckRunRecovery;
use Gaia\Libraries\Workflows\SubProcessCall;
use Gaia\Libraries\Workflows\SubProcessReturn;
use Gaia\Libraries\Workflows\TokenStatus;
use Gaia\Libraries\Workflows\TriggerMatcher;
use Gaia\Libraries\Workflows\WaitingAgentStepTimers;
use Gaia\Libraries\Workflows\UserReplies;
use Gaia\Libraries\Workflows\WorkflowAction;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowResumeJob;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Gaia\Libraries\Workflows\WorkflowStep;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Gaia\Libraries\Workflows\WorkflowStepJob;
use Gaia\Libraries\Workflows\WorkflowStepQueue;
use Gaia\MVC\Models\Issue;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowChangeOutbox;
use Gaia\Tests\Libraries\Workflows\InMemoryWorkflowVersions;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the durable runtime's resume, child-run and recovery paths (Runtime D-008) on the test
 * database: an answer queues a workflow.resume job instead of running the workflow in the caller, a run's change
 * starts the runs it triggers as runs of their own through the outbox, and a run whose job was lost is taken on again
 * on the next clock tick. The graph reader, the trigger matcher and the actions are stubs that answer only for this
 * test's workflows. The test deletes its own rows afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DurableRunPathsTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface The shared `db`: the work connection, which Gaia's models use
     */
    private $db;

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $control;

    /**
     * @var string
     */
    private $project;

    /**
     * @var array[] workflowId => {status, nodes, edges}: the draft
     */
    private $workflows = [];

    /**
     * @var array eventName => [workflowId, trigger node id]
     */
    private $triggers = [];

    /**
     * @var InMemoryWorkflowVersions The published versions of this test's workflows, which runs are pinned to
     */
    private $versions;

    /**
     * @var array[] The `error` values the stub add_comment action saw, one per step it took
     */
    public static $errorsSeen = [];

    /**
     * @var bool Whether the stub notify action fails (a retry test turns it off)
     */
    public static $notifyFails = true;

    /**
     * @var WorkflowStepException|null What the failing stub notify action throws; its default failure when null
     */
    public static $notifyError = null;

    /**
     * @var array[] The `compensated` values the stub assign action saw, one per step it took
     */
    public static $compensatedSeen = [];

    /**
     * @var array[] The run's status, error and finishedAt as the stub assign action saw them, one per step it took
     */
    public static $runsSeen = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->db = $di->getShared('db');
        $this->control = $di->get('db');
        $this->project = 'drp-project-' . substr(md5(uniqid('', true)), 0, 12);
        $this->workflows = [];
        $this->triggers = [];
        $this->versions = new InMemoryWorkflowVersions();
        self::$errorsSeen = [];
        self::$notifyFails = true;
        self::$notifyError = null;
        self::$compensatedSeen = [];
        self::$runsSeen = [];
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ([$this->db, $this->control] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        foreach (array_keys($this->workflows) as $workflowId) {
            $runs = 'SELECT id FROM workflow_runs WHERE "workflowId" = ?';
            $this->db->execute(
                'DELETE FROM jobs WHERE "runId" IN (' . $runs . ') OR "stepId" IN'
                . ' (SELECT id FROM workflow_run_steps WHERE "runId" IN (' . $runs . '))',
                [$workflowId, $workflowId]
            );
            $this->db->execute('DELETE FROM workflow_actor_steps WHERE "workflowId" = ?', [$workflowId]);
            $this->db->execute('DELETE FROM workflow_run_steps WHERE "runId" IN (' . $runs . ')', [$workflowId]);
            $this->db->execute('DELETE FROM run_tokens WHERE "runId" IN (' . $runs . ')', [$workflowId]);
            $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" = ?', [$workflowId]);
        }
        $this->db->execute('DELETE FROM outbox WHERE "projectId" = ?', [$this->project]);
        $this->control->close();
    }

    /**
     * Acceptance: the asked user's reply answers the actor step and queues a workflow.resume job keyed by the step id
     * in the reply's transaction; the run is not taken on in the caller. A worker then answers the journal step and
     * takes the run on from the answered port through step jobs.
     *
     * @return void
     */
    public function testAReplyResumesTheRunThroughAJob()
    {
        list($runId, $stepId) = $this->waitingRun($this->askThenEnd('wf-a'));

        $answered = (new UserReplies(new ActorSteps(), new QueuedStepResumer()))
            ->commented('issue', $runId, 'user-ada', 'comment-1', 'Yes, ship it');

        $this->assertSame(1, $answered);
        $this->assertSame('waiting', $this->runRow($runId)['status'], 'the reply does not run the workflow');
        $job = $this->db->fetchOne('SELECT * FROM jobs WHERE "idempotencyKey" = ?', Enum::FETCH_ASSOC, [$stepId]);
        $this->assertSame(
            [WorkflowResumeJob::KIND, 'internal', 'queued', $stepId],
            [$job['kind'], $job['lane'], $job['status'], $job['stepId']]
        );

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $steps = $this->steps($runId);
        $this->assertSame(['trigger', 'ask', 'done'], array_column($steps, 'nodeId'));
        $this->assertSame(['completed', 'replied'], [$steps[1]['status'], $steps[1]['port']]);
        $this->assertSame('Yes, ship it', json_decode($steps[1]['outputs'], true)['reply']);
        $this->assertSame('succeeded', $this->db->fetchColumn('SELECT status FROM jobs WHERE id = ?', [$job['id']]));
    }

    /**
     * Disabling a workflow stops new runs only (PP-015): an answer to a run waiting in a disabled workflow takes it on
     * to the end, and a resume job for a step that no longer waits does nothing.
     *
     * @return void
     */
    public function testADisabledWorkflowLetsAWaitingRunFinishAndAnAnsweredStepIsNotResumedAgain()
    {
        $workflowId = $this->askThenEnd('wf-a');
        list($runId, $stepId) = $this->waitingRun($workflowId);
        $this->workflows[$workflowId]['status'] = 'Disabled';

        (new QueuedStepResumer())->resume($stepId, 'replied', ['reply' => 'first']);
        $this->worker()->drain(['internal']);

        $this->assertSame(['completed', null], [$this->runRow($runId)['status'], $this->runRow($runId)['error']]);
        $this->assertSame(['trigger', 'ask', 'done'], array_column($this->steps($runId), 'nodeId'));

        (new QueuedStepResumer())->resume($stepId, 'reassigned', ['assigneeId' => 'user-bob']);
        $this->worker()->drain(['internal']);

        $this->assertSame('replied', $this->steps($runId)[1]['port']);
        $this->assertCount(3, $this->steps($runId));
    }

    /**
     * Acceptance (PP-015): a run waiting on ask_user resumes on the version it started on, after a newer version
     * changed the step its answer leads to; every step it journals is one of that version's nodes.
     *
     * @return void
     */
    public function testAWaitingRunResumesOnItsOwnVersionAfterANewerVersionChangedTheNextStep()
    {
        $workflowId = $this->askThenEnd('wf-pin');
        list($runId, $stepId) = $this->waitingRun($workflowId);
        $pinned = $this->runRow($runId)['workflowVersionId'];
        $this->publish($workflowId, [
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('ask', 'actor', 'ask_user'),
            $this->node('v2-done', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'v2-done']]);

        (new QueuedStepResumer())->resume($stepId, 'replied', ['reply' => 'yes']);
        $this->worker()->drain(['internal']);

        $run = $this->runRow($runId);
        $this->assertSame(
            ['completed', $pinned, '1'],
            [$run['status'], $run['workflowVersionId'], (string) $run['workflowVersion']]
        );
        $this->assertSame(['trigger', 'ask', 'done'], array_column($this->steps($runId), 'nodeId'), 'v1\'s path');
    }

    /**
     * Acceptance (PP-015): an event after a new version is published starts its run on that version, and the run
     * takes its steps from it.
     *
     * @return void
     */
    public function testANewEventAfterPublishingStartsTheRunOnTheNewVersion()
    {
        $workflowId = $this->endsAt('wf-next', 'issue.status.changed');
        $second = $this->publish($workflowId, [
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('v2-done', 'action', 'end'),
        ], [['trigger', 'next', 'v2-done']]);

        $this->appendEvent('issue.status.changed', ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);
        $this->worker()->drain(['internal']);

        $run = $this->runsOf($workflowId)[0];
        $this->assertSame([$second['id'], '2'], [$run['workflowVersionId'], (string) $run['workflowVersion']]);
        $this->assertSame('completed', $this->runRow($run['id'])['status']);
        $this->assertSame(['trigger', 'v2-done'], array_column($this->steps($run['id']), 'nodeId'));
    }

    /**
     * A run with no version to take its steps from is failed with a clear error, not walked on the draft.
     *
     * @return void
     */
    public function testARunNotPinnedToAVersionIsRefused()
    {
        list($runId, $stepId) = $this->waitingRun($this->askThenEnd('wf-unpinned'), false);

        (new QueuedStepResumer())->resume($stepId, 'replied', ['reply' => 'yes']);
        $this->worker()->drain(['internal']);

        $this->assertSame(['failed', RunRefusals::NOT_PINNED], [
            $this->runRow($runId)['status'], $this->runRow($runId)['error'],
        ]);
    }

    /**
     * Acceptance: a 'Run agent' step never claimed reaches its timeout outcome at its claim deadline with only the
     * workers running: the claim timer times the step out and queues the resume, which takes the run on by `failed`.
     * The finish timer of the timed-out step then does nothing.
     *
     * @return void
     */
    public function testAnUnclaimedAgentStepTimesOutAtItsDeadlineUnderDrain()
    {
        $past = gmdate('Y-m-d H:i:s', time() - 5);
        list($runId, $stepId) = $this->agentWaitingRun($this->agentThenEnd('wf-t'), 'pending', $past, $past);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $step = $this->actorStep($stepId);
        $this->assertSame(['timed_out', 'failed'], [$step['status'], $step['outcome']]);
        $this->assertSame("The agent's runtime did not claim the step by {$past} UTC.", $step['comment']);
        $steps = $this->steps($runId);
        $this->assertSame(['trigger', 'agent', 'done'], array_column($steps, 'nodeId'));
        $this->assertSame('failed', $steps[1]['port']);
        $this->assertSame(['succeeded', 'succeeded'], $this->timerStatuses($stepId));
    }

    /**
     * A timer whose deadline is not due yet leaves the step waiting; the timers of a finished step do nothing.
     *
     * @return void
     */
    public function testTheTimersOfAFinishedOrNotYetDueStepDoNothing()
    {
        $workflowId = $this->agentThenEnd('wf-t');
        $past = gmdate('Y-m-d H:i:s', time() - 5);
        $later = gmdate('Y-m-d H:i:s', time() + 3600);
        list($finishedRun, $finishedStep) = $this->agentWaitingRun($workflowId, 'finished', $past, $past);
        list($waitingRun, $waitingStep) = $this->agentWaitingRun($workflowId, 'claimed', $past, $later);

        $this->worker()->drain(['internal']);

        $this->assertSame('waiting', $this->runRow($finishedRun)['status']);
        $this->assertSame('finished', $this->actorStep($finishedStep)['status']);
        $this->assertSame(['succeeded', 'succeeded'], $this->timerStatuses($finishedStep));
        $this->assertSame('waiting', $this->runRow($waitingRun)['status']);
        $this->assertSame('claimed', $this->actorStep($waitingStep)['status']);
        $this->assertSame(['succeeded', 'queued'], $this->timerStatuses($waitingStep));
    }

    /**
     * A deadline timer not run by its dueAt plus the timer grace shows in runtime_overdue as a timer.fire, and queueing
     * the timers again (as the start-up backfill does) adds no second live job.
     *
     * @return void
     */
    public function testALateDeadlineTimerIsAnOverdueTimerFire()
    {
        $late = gmdate('Y-m-d H:i:s', time() - 3600);
        list(, $stepId) = $this->agentWaitingRun($this->agentThenEnd('wf-t'), 'pending', $late, $late);
        $this->queueTimers(['id' => $stepId, 'claimBy' => $late, 'finishBy' => $late]);

        $timers = $this->db->fetchAll(
            'SELECT id FROM jobs WHERE "stepId" = ? AND kind IN (?, ?)',
            Enum::FETCH_ASSOC,
            [$stepId, AgentStepTimers::CLAIM_KIND, AgentStepTimers::FINISH_KIND]
        );
        $this->assertCount(2, $timers, 'queued once while live');
        foreach ($timers as $timer) {
            $overdue = $this->db->fetchColumn(
                'SELECT COUNT(*) FROM runtime_overdue WHERE kind = ? AND "subjectId" = ?',
                [OverdueExpectations::TIMER_FIRE, $timer['id']]
            );
            $this->assertSame(1, (int) $overdue);
        }
    }

    /**
     * Steps waiting before their timers existed get them at worker start (WaitingAgentStepTimers): a pending step both,
     * a claimed one the finish timer only, a finished one none; a second run queues no second live job.
     *
     * @return void
     */
    public function testWaitingStepsWithoutTimersGetThemAtWorkerStart()
    {
        $workflowId = $this->agentThenEnd('wf-t');
        $later = gmdate('Y-m-d H:i:s', time() + 3600);
        list(, $pending) = $this->agentWaitingRun($workflowId, 'pending', $later, $later, false);
        list(, $claimed) = $this->agentWaitingRun($workflowId, 'claimed', $later, $later, false);
        list(, $finished) = $this->agentWaitingRun($workflowId, 'finished', $later, $later, false);
        $backfill = new WaitingAgentStepTimers(new RuntimeConfig());

        foreach ([1, 2] as $run) {
            $this->db->begin();
            $backfill->queueMissing($this->db);
            $this->db->commit();
        }

        $kinds = function (string $stepId): array {
            return array_column($this->db->fetchAll(
                'SELECT kind FROM jobs WHERE "stepId" = ? ORDER BY kind',
                Enum::FETCH_ASSOC,
                [$stepId]
            ), 'kind');
        };
        $this->assertSame([AgentStepTimers::CLAIM_KIND, AgentStepTimers::FINISH_KIND], $kinds($pending));
        $this->assertSame([AgentStepTimers::FINISH_KIND], $kinds($claimed));
        $this->assertSame([], $kinds($finished));
        $this->db->execute('DELETE FROM jobs WHERE "stepId" IN (?, ?)', [$pending, $claimed]);
    }

    /**
     * Acceptance: a run that changes an issue writes the change's event to the outbox with the run as its origin, and
     * the dispatcher starts the child run as a run of its own, with the run's chain and depth. The parent's own
     * workflow is not started again by its change.
     *
     * @return void
     */
    public function testARunThatChangesAnIssueStartsTheChildRunAsItsOwnRun()
    {
        $parentId = $this->changesIssue('wf-parent', 'issue.created');
        $this->endsAt('wf-child', 'issue.status.changed');
        $this->triggers['issue.status.changed'][] = [$parentId, 'trigger'];

        $this->appendEvent('issue.created', ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher', 'internal']);

        $parent = $this->runsOf('wf-parent');
        $this->assertCount(1, $parent, 'the parent is not started again by its own change');
        $this->assertSame('completed', $parent[0]['status']);
        $row = $this->db->fetchOne(
            'SELECT * FROM outbox WHERE "projectId" = ? AND "eventName" = ?',
            Enum::FETCH_ASSOC,
            [$this->project, 'issue.status.changed']
        );
        $this->assertSame(
            ['type' => 'run', 'id' => $parent[0]['id'], 'chain' => [], 'depth' => 1],
            json_decode($row['origin'], true)
        );
        $this->assertNotNull($row['dispatchedAt']);

        $child = $this->runsOf('wf-child');
        $this->assertCount(1, $child);
        $this->assertSame([$parent[0]['id'], 1, 'completed'], [$child[0]['parentRunId'], (int) $child[0]['depth'], $child[0]['status']]);
        $this->assertSame([$parent[0]['id'], $parent[0]['id']], [$parent[0]['chain'], $child[0]['chain']], 'both runs are in the parent\'s chain');
        $this->assertSame(
            ['id' => $parent[0]['id'], 'chain' => [$parent[0]['id']], 'workflowIds' => [$parentId], 'depth' => 1],
            json_decode($child[0]['inputs'], true)[LoopGuard::KEY]
        );
    }

    /**
     * Acceptance: runs nest at most the configured depth (CascadeLimits, default 5): an event whose origin is one
     * deeper starts nothing, one at the limit still starts its run.
     *
     * @return void
     */
    public function testAChildRunDeeperThanTheLimitIsRefused()
    {
        $max = CascadeLimits::maxDepth();
        $this->endsAt('wf-child', 'issue.status.changed');
        $runId = $this->runRowFor($this->endsAt('wf-other', 'issue.unused'), 'completed');

        $this->appendEvent('issue.status.changed', ['type' => 'run', 'id' => $runId, 'chain' => [], 'depth' => $max + 1]);
        $this->worker()->drain(['dispatcher', 'internal']);
        $this->assertCount(0, $this->runsOf('wf-child'), 'one deeper than the limit is refused');

        $this->appendEvent('issue.status.changed', ['type' => 'run', 'id' => $runId, 'chain' => [], 'depth' => $max]);
        $this->worker()->drain(['dispatcher', 'internal']);
        $deep = array_values(array_filter($this->runsOf('wf-child'), function (array $run) use ($max) {
            return (int) $run['depth'] === $max;
        }));
        $this->assertCount(1, $deep, 'the limit still starts');
    }

    /**
     * Acceptance: a run whose step job was lost is taken on again on the next tick: its last journaled step is queued
     * again with the same key and the run completes without that step being carried out twice. A run still inside its
     * quiet period, or with a live job, is left alone; a run whose job is dead fails.
     *
     * @return void
     */
    public function testARunWhoseJobWasLostIsRecoveredOnTheNextTick()
    {
        $this->endsAt('wf-lost', 'issue.status.changed');
        $this->appendEvent('issue.status.changed', ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);
        $runId = $this->runsOf('wf-lost')[0]['id'];
        $queue = new PostgresJobQueue($this->db, new RuntimeConfig());
        $recovery = new StuckRunRecovery($this->db, $queue, $this->versions);

        $later = new \DateTimeImmutable('+' . (StuckRunRecovery::QUIET_SECONDS + 60) . ' seconds');
        $this->assertSame([], $this->recovered($recovery->recover($later), $runId), 'a run with a live job is not stuck');

        $this->db->execute('DELETE FROM jobs WHERE "runId" = ?', [$runId]);
        $this->assertSame([], $this->recovered($recovery->recover(), $runId), 'a quiet period first');
        $this->assertSame(
            [['id' => $runId, 'status' => StuckRunRecovery::QUEUED]],
            $this->recovered($recovery->recover($later), $runId)
        );
        $this->assertSame([$runId . ':1'], array_column($this->jobsOf($runId), 'idempotencyKey'));

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame(['trigger', 'done'], array_column($this->steps($runId), 'nodeId'));

        // The job of step 2 died before step 2 was journaled: the last journaled step is 1, whose job succeeded.
        $this->db->execute('UPDATE workflow_runs SET status = ? WHERE id = ?', ['running', $runId]);
        $this->db->execute('DELETE FROM workflow_run_steps WHERE "runId" = ? AND sequence = 2', [$runId]);
        $this->db->execute('UPDATE jobs SET status = ?, "lastError" = ? WHERE "runId" = ? AND "idempotencyKey" = ?', [
            'dead', 'boom', $runId, $runId . ':2',
        ]);
        $this->assertSame(
            [['id' => $runId, 'status' => StuckRunRecovery::FAILED]],
            $this->recovered($recovery->recover($later), $runId)
        );
        $this->assertSame('The job of step 2 is dead: boom', $this->runRow($runId)['error']);
    }

    /**
     * Acceptance (Workflows D-004): a dispatched run's steps advance its one token; every journal row carries it, the
     * token ends with the run's last step and the run completes because no token remains. Its step jobs share the
     * run's concurrency key.
     *
     * @return void
     */
    public function testARunsStepsAdvanceItsTokenAndTheRunCompletesWhenNoTokenRemains()
    {
        $this->endsAt('wf-token', 'issue.status.changed');
        $this->appendEvent('issue.status.changed', ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);
        $runId = $this->runsOf('wf-token')[0]['id'];
        $tokens = $this->tokensOf($runId);
        $this->assertSame([['trigger', 'active']], array_map(function (array $token) {
            return [$token['nodeId'], $token['status']];
        }, $tokens));
        $this->assertSame('run:' . $runId, $this->jobsOf($runId)[0]['concurrencyKey']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame(2, (int) $this->runRow($runId)['lastSequence']);
        $this->assertSame(
            [$tokens[0]['id'], $tokens[0]['id']],
            array_column($this->steps($runId), 'tokenId'),
            'every journal row carries the token'
        );
        $this->assertSame(['done', 'done'], [$this->tokensOf($runId)[0]['nodeId'], $this->tokensOf($runId)[0]['status']]);
    }

    /**
     * Acceptance (Workflows D-004): a run left waiting before tokens is given its token at worker start, waiting at
     * its waiting step, with its journal rows stamped; a reply then resumes that token and the run completes.
     *
     * @return void
     */
    public function testABackfilledWaitingRunResumes()
    {
        list($runId, $stepId) = $this->waitingRun($this->askThenEnd('wf-backfill'));

        $backfilled = (new RunTokenBackfill($this->control))->run();
        $this->assertContains($runId, $backfilled);
        $this->assertNotContains($runId, (new RunTokenBackfill($this->control))->run(), 'a run with a token is left alone');
        $tokens = $this->tokensOf($runId);
        $this->assertCount(1, $tokens);
        $this->assertSame(['ask', 'waiting'], [$tokens[0]['nodeId'], $tokens[0]['status']]);
        $this->assertSame([$tokens[0]['id'], $tokens[0]['id']], array_column($this->steps($runId), 'tokenId'));

        (new QueuedStepResumer())->resume($stepId, 'replied', ['reply' => 'go']);
        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame(['trigger', 'ask', 'done'], array_column($this->steps($runId), 'nodeId'));
        $this->assertSame(array_fill(0, 3, $tokens[0]['id']), array_column($this->steps($runId), 'tokenId'));
        $this->assertSame('done', $this->tokensOf($runId)[0]['status']);
    }

    /**
     * A run started before tokens and never backfilled is adopted by the resume that takes it on.
     *
     * @return void
     */
    public function testAWaitingRunWithoutATokenIsAdoptedByItsResume()
    {
        list($runId, $stepId) = $this->waitingRun($this->askThenEnd('wf-adopt'));

        (new QueuedStepResumer())->resume($stepId, 'replied', ['reply' => 'go']);
        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $tokens = $this->tokensOf($runId);
        $this->assertCount(1, $tokens);
        $this->assertSame('done', $tokens[0]['status']);
        $this->assertSame(array_fill(0, 3, $tokens[0]['id']), array_column($this->steps($runId), 'tokenId'));
    }

    /**
     * A resume whose token does not wait is refused before it answers the step: nothing is written.
     *
     * @return void
     */
    public function testAResumeWhoseTokenDoesNotWaitWritesNothing()
    {
        list($runId, $stepId) = $this->waitingRun($this->askThenEnd('wf-refused'));
        $token = (new RunTokens($this->db))->open($runId, 'ask', TokenStatus::ACTIVE);
        $this->db->execute('UPDATE workflow_run_steps SET "tokenId" = ? WHERE "runId" = ?', [$token, $runId]);

        (new QueuedStepResumer())->resume($stepId, 'replied', ['reply' => 'go']);
        $this->worker()->drain(['internal']);

        $this->assertSame('waiting', $this->runRow($runId)['status']);
        $steps = $this->steps($runId);
        $this->assertSame(['trigger', 'ask'], array_column($steps, 'nodeId'), 'no step was queued');
        $this->assertSame('waiting', end($steps)['status'], 'the step was not answered');
        $this->assertSame([['nodeId' => 'ask', 'status' => 'active']], array_map(function ($t) {
            return ['nodeId' => $t['nodeId'], 'status' => $t['status']];
        }, $this->tokensOf($runId)));
    }

    /**
     * A running run whose tokens all ended is settled from them by recovery, not given a new token.
     *
     * @return void
     */
    public function testARunningRunWhoseTokensEndedIsSettledNotAdopted()
    {
        $runId = $this->runRowFor($this->askThenEnd('wf-settle'), 'running');
        $tokens = new RunTokens($this->db);
        $tokens->end($tokens->open($runId, 'done'));
        $recovery = new StuckRunRecovery($this->db, new PostgresJobQueue($this->db, new RuntimeConfig()), $this->versions);

        $later = new \DateTimeImmutable('+' . (StuckRunRecovery::QUIET_SECONDS + 60) . ' seconds');
        $this->assertSame(
            [['id' => $runId, 'status' => StuckRunRecovery::SETTLED]],
            $this->recovered($recovery->recover($later), $runId)
        );
        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertCount(1, $this->tokensOf($runId), 'no token was opened');
        $this->assertSame([], $this->jobsOf($runId));
    }

    /**
     * Cancelling a run cancels every live token of it.
     *
     * @return void
     */
    public function testCancellingARunCancelsEveryToken()
    {
        list($runId) = $this->waitingRun($this->askThenEnd('wf-cancel'));
        $tokens = new RunTokens($this->db);
        $tokens->open($runId, 'ask', TokenStatus::WAITING);
        $tokens->open($runId, 'done', TokenStatus::ACTIVE);
        $ended = $tokens->open($runId, 'trigger', TokenStatus::ACTIVE);
        $tokens->end($ended);

        $this->assertTrue((new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig())))->cancel($runId));

        $statuses = array_column($this->tokensOf($runId), 'status');
        sort($statuses);
        $this->assertSame(['cancelled', 'cancelled', 'done'], $statuses);
    }

    /**
     * A run stands where its tokens put it, and with several live tokens its step sequences come from its counter.
     *
     * @return void
     */
    public function testARunStandsWhereItsTokensPutItAndItsSequencesStayUnique()
    {
        $runId = $this->runRowFor($this->askThenEnd('wf-status'), 'running');
        $tokens = new RunTokens($this->db);
        $sequences = new RunSequence($this->db);
        $this->assertSame('completed', $tokens->runStatus($runId), 'no token remains');

        $waiting = $tokens->open($runId, 'ask', TokenStatus::WAITING);
        $active = $tokens->open($runId, 'done');
        $this->assertSame(['running', 2], [$tokens->runStatus($runId), $tokens->liveCount($runId)]);
        $this->assertSame([1, 2, 3], [$sequences->next($runId), $sequences->next($runId), $sequences->after($runId, 2)]);
        $this->assertSame(4, $sequences->next($runId), 'a sequence handed out is never handed out again');

        $tokens->end($active);
        $this->assertSame('waiting', $tokens->runStatus($runId), 'every live token waits');
        $tokens->move($waiting, 'done', TokenStatus::ACTIVE);
        $this->assertSame('running', $tokens->runStatus($runId));
        $tokens->endAll($runId, TokenStatus::FAILED);
        $statuses = array_column($this->tokensOf($runId), 'status');
        sort($statuses);
        $this->assertSame(['done', 'failed'], $statuses);
        $this->assertSame('completed', $tokens->runStatus($runId));
    }

    /**
     * A run whose tokens all ended is never adopted again, stands as its tokens ended, and its only live token skips a
     * sequence an ended branch journaled.
     *
     * @return void
     */
    public function testARunWhoseTokensEndedIsNotAdoptedAndKeepsItsSequencesUnique()
    {
        $runId = $this->runRowFor($this->askThenEnd('wf-ended'), 'running');
        $tokens = new RunTokens($this->db);
        $sequences = new RunSequence($this->db);
        $failed = $tokens->open($runId, 'ask');
        $tokens->end($failed, TokenStatus::FAILED);
        $this->assertSame('failed', $tokens->runStatus($runId), 'every token failed');
        $this->assertNull($tokens->adopt($runId, null, 'ask'), 'a run that had tokens is not adopted again');
        $this->assertCount(1, $this->tokensOf($runId));

        $ended = $tokens->open($runId, 'done');
        $live = $tokens->open($runId, 'ask');
        $now = RunJournal::now();
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status, port, inputs,'
            . ' outputs, "tokenId", "startedAt", "dateCreated", "dateModified", deleted) VALUES'
            . ' (?, ?, 6, \'done\', \'end\', \'end\', \'completed\', NULL, \'{}\', \'{}\', ?, ?, ?, ?, false)',
            [create_guid(), $runId, $ended, $now, $now, $now]
        );
        $tokens->end($ended);
        $this->assertSame(7, $sequences->after($runId, 5, $live), 'sequence 6 is the ended branch\'s');
        $this->assertSame(8, $sequences->after($runId, 7, $live));
    }

    /**
     * Acceptance: a split into two set_field branches joined with `all` goes on from the join once, after both
     * branches arrived; the split's token is done, each branch ran on a child token of it, and the run completes.
     *
     * @return void
     */
    public function testASplitJoinedWithAllGoesOnOnceBothBranchesArrived()
    {
        $runId = $this->parallelRun('wf-all', ['mode' => 'all']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $nodes = array_column($this->steps($runId), 'nodeId');
        $this->assertSame(1, $this->joinsTaken($runId));
        $this->assertSame(1, $this->timesIn('done', $nodes));
        $this->assertSame(['trigger', 'split'], array_slice($nodes, 0, 2));
        $this->assertSame('join', $nodes[count($nodes) - 2], 'the join goes on after both branches');
        $tokens = $this->tokensOf($runId);
        $this->assertCount(4, $tokens, 'the run token, one per branch and the join token');
        $this->assertSame(['done'], array_values(array_unique(array_column($tokens, 'status'))));
        $branches = array_values(array_filter($tokens, function (array $token) {
            return $token['parentTokenId'] !== null;
        }));
        $this->assertSame([$tokens[0]['id'], $tokens[0]['id']], array_column($branches, 'parentTokenId'));
        $this->assertSame(['join', 'join'], array_column($branches, 'joinNodeId'));
        $sequences = array_column($this->steps($runId), 'sequence');
        $this->assertSame(count($sequences), count(array_unique($sequences)), 'sequences stay unique');
    }

    /**
     * Acceptance: a join in mode `any` goes on with the first branch and absorbs the second arrival: the late token
     * is done, not cancelled, and the path after the join runs once.
     *
     * @return void
     */
    public function testAJoinInModeAnyGoesOnOnceAndAbsorbsTheSecondArrival()
    {
        $runId = $this->parallelRun('wf-any', ['mode' => 'any']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $nodes = array_column($this->steps($runId), 'nodeId');
        $this->assertSame(1, $this->joinsTaken($runId));
        $this->assertSame(1, $this->timesIn('done', $nodes));
        $this->assertSame(2, $this->timesIn('a', $nodes) + $this->timesIn('b', $nodes), 'both branches ran');
        $absorbed = array_values(array_filter($this->steps($runId), function (array $step) {
            return $step['status'] === 'arrived';
        }));
        $this->assertCount(1, $absorbed, 'the late arrival is journaled');
        $this->assertSame(['absorbed' => true], json_decode($absorbed[0]['outputs'], true));
        $this->assertSame(['done'], array_values(array_unique(array_column($this->tokensOf($runId), 'status'))));
    }

    /**
     * Acceptance: a join in mode `n` with count 2 of three branches goes on once.
     *
     * @return void
     */
    public function testAJoinInModeNGoesOnOnceNBranchesArrived()
    {
        $runId = $this->parallelRun('wf-n', ['mode' => 'n', 'count' => '2'], ['a', 'b', 'c']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $nodes = array_column($this->steps($runId), 'nodeId');
        $this->assertSame(1, $this->joinsTaken($runId));
        $this->assertSame(1, $this->timesIn('done', $nodes));
        $this->assertCount(5, $this->tokensOf($runId), 'the run token, three branches and the join token');
    }

    /**
     * Acceptance: a branch waiting on ask_user holds a join in mode `all`: the other branch arrives and the run waits;
     * the reply takes the waiting branch to the join, which goes on once.
     *
     * @return void
     */
    public function testABranchWaitingOnAskUserHoldsTheJoin()
    {
        $runId = $this->parallelRun('wf-hold', ['mode' => 'all'], ['a', 'ask']);

        $this->worker(true)->drain(['internal']);

        $this->assertSame('waiting', $this->runRow($runId)['status']);
        $this->assertSame(0, $this->joinsTaken($runId));
        $statuses = [];
        foreach ($this->tokensOf($runId) as $token) {
            $statuses[$token['nodeId']] = $token['status'];
        }
        $this->assertSame(['join' => 'arrived', 'ask' => 'waiting'], array_intersect_key($statuses, ['join' => 1, 'ask' => 1]));

        $ask = array_values(array_filter($this->steps($runId), function (array $step) {
            return $step['nodeId'] === 'ask';
        }))[0];
        (new QueuedStepResumer())->resume($ask['id'], 'replied', ['reply' => 'Yes']);
        $this->worker(true)->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $nodes = array_column($this->steps($runId), 'nodeId');
        $this->assertSame(1, $this->joinsTaken($runId));
        $this->assertSame(1, $this->timesIn('done', $nodes));
    }

    /**
     * A failure in one branch fails the run: the failing token fails and its sibling is cancelled, and the join
     * never goes on.
     *
     * @return void
     */
    public function testAFailedBranchFailsTheRunAndCancelsItsSiblings()
    {
        $runId = $this->parallelRun('wf-fail', ['mode' => 'all'], ['a', 'boom']);

        $this->worker()->drain(['internal']);

        $this->assertSame('failed', $this->runRow($runId)['status']);
        $this->assertSame(0, $this->joinsTaken($runId));
        $statuses = [];
        foreach ($this->tokensOf($runId) as $token) {
            if ($token['parentTokenId'] !== null) {
                $statuses[] = $token['status'];
            }
        }
        sort($statuses);
        $this->assertSame(['cancelled', 'failed'], $statuses);
    }

    /**
     * Acceptance (Workflows D-008): a step that fails non_retryable takes its node's `error:non_retryable` edge over
     * the catch-all; the step is journaled failed with that port and its class and message as outputs, the run goes
     * on and completes, and the next step reads the failure as `error`.
     *
     * @return void
     */
    public function testANonRetryableFailureTakesItsClassPortAndTheNextStepReadsTheError()
    {
        $runId = $this->failingRun('wf-err-class', 'notify', ['error:non_retryable' => 'handle', 'error' => 'other']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $boom = $this->stepAt($runId, 'boom');
        $this->assertSame(['failed', 'error:non_retryable', 'The branch failed.'], [
            $boom['status'], $boom['port'], $boom['error'],
        ]);
        $failure = ['class' => 'non_retryable', 'message' => 'The branch failed.'];
        $this->assertSame($failure, json_decode($boom['outputs'], true));
        $this->assertNull($this->stepAt($runId, 'other'), 'the specific port wins over the catch-all');
        $this->assertSame([$failure], self::$errorsSeen);
    }

    /**
     * Acceptance (Integrations D-027): a create for a remote record already linked fails non_retryable and takes the
     * error port; the failed step's outputs, which the next step reads as `error`, name the linked record.
     *
     * @return void
     */
    public function testARemoteRecordAlreadyLinkedTakesTheErrorPortWithTheLinkedRecord()
    {
        $linked = ['entityType' => 'Issue', 'localId' => 'issue-7', 'remoteType' => 'jira.issue', 'remoteId' => '10001'];
        self::$notifyError = new RemoteRecordLinked($linked);
        $runId = $this->failingRun('wf-err-linked', 'notify', ['error:non_retryable' => 'handle', 'error' => 'other']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $boom = $this->stepAt($runId, 'boom');
        $this->assertSame(['failed', 'error:non_retryable'], [$boom['status'], $boom['port']]);
        $failure = [
            'class' => 'non_retryable',
            'message' => 'Remote record jira.issue 10001 is already linked to Issue issue-7.',
            'linked' => $linked,
        ];
        $this->assertSame($failure, json_decode($boom['outputs'], true));
        $this->assertSame([$failure], self::$errorsSeen);
    }

    /**
     * Workflows D-008: only the step right after the error port reads `error`; a later step on the branch does not
     * read the handled failure again.
     *
     * @return void
     */
    public function testOnlyTheStepAfterTheErrorPortReadsTheError()
    {
        $runId = $this->failingRun('wf-err-once', 'notify', ['error' => 'handle'], true);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame('completed', $this->stepAt($runId, 'later')['status']);
        $this->assertSame([['class' => 'non_retryable', 'message' => 'The branch failed.'], null], self::$errorsSeen);
    }

    /**
     * Acceptance (Workflows D-008): a failure of a class with no port of its own takes the catch-all `error`.
     *
     * @return void
     */
    public function testAFailureOfAnotherClassFallsBackToTheCatchAll()
    {
        $runId = $this->failingRun('wf-err-all', 'create_wiki', ['error:non_retryable' => 'other', 'error' => 'handle']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $boom = $this->stepAt($runId, 'boom');
        $this->assertSame(['failed', 'error'], [$boom['status'], $boom['port']]);
        $this->assertNull($this->stepAt($runId, 'other'));
        $this->assertSame([['class' => 'needs_attention', 'message' => 'The token was revoked.']], self::$errorsSeen);
    }

    /**
     * Acceptance (Workflows D-008): with no matching error edge the failed step fails the run, as before.
     *
     * @return void
     */
    public function testAFailureWithoutAnErrorEdgeFailsTheRun()
    {
        $runId = $this->failingRun('wf-err-none', 'notify', ['error:needs_attention' => 'handle']);

        $this->worker()->drain(['internal']);

        $this->assertSame('failed', $this->runRow($runId)['status']);
        $this->assertSame('The branch failed.', $this->runRow($runId)['error']);
        $this->assertNull($this->stepAt($runId, 'boom')['port']);
        $this->assertSame([], self::$errorsSeen);
    }

    /**
     * Acceptance: a run failed at its step retries from that step and completes, on its own version, keeping its
     * failed row beside the new one; the same step job runs again and the run's finish clears the failure.
     *
     * @return void
     */
    public function testAFailedRunRetriesFromItsFailedStepAndCompletes()
    {
        $runId = $this->failingRun('wf-retry', 'notify', []);
        $this->worker()->drain(['internal']);
        $this->assertSame('failed', $this->runRow($runId)['status']);

        self::$notifyFails = false;
        $this->retrier()->retry($runId);
        $this->assertSame(['running', null], [$this->runRow($runId)['status'], $this->runRow($runId)['error']]);
        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $boomSteps = array_values(array_filter($this->steps($runId), function (array $step) {
            return $step['nodeId'] === 'boom';
        }));
        $this->assertSame(['failed', 'completed'], array_column($boomSteps, 'status'));
    }

    /**
     * Acceptance: a run that did not fail is refused with 422.
     *
     * @return void
     */
    public function testARunThatDidNotFailCannotBeRetried()
    {
        $runId = $this->runRowFor($this->askThenEnd('wf-retry-no'), 'completed');
        $this->expectException(RunRetryRefusal::class);
        $this->expectExceptionCode(422);
        $this->retrier()->retry($runId);
    }

    /**
     * @return RunRetry
     */
    private function retrier(): RunRetry
    {
        return new RunRetry($this->db, new PostgresJobQueue($this->db, new RuntimeConfig()), $this->versions);
    }

    /**
     * Acceptance (Workflows D-020): a failed run is replayed with the same input as a new run linked to it, on the
     * workflow's current version and in the original's chain, and the replay runs to its end.
     *
     * @return void
     */
    public function testAReplayIsALinkedRunWithTheSameInputOnTheCurrentVersionAndItRuns()
    {
        $originalId = $this->failingRun('wf-replay', 'notify', []);
        $this->worker()->drain(['internal']);
        $workflowId = 'wf-replay' . $this->suffix();
        $this->workflows[$workflowId]['scope'] = [$this->project];
        $second = $this->publish($workflowId, [
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('v2-done', 'action', 'end'),
        ], [['trigger', 'next', 'v2-done']]);

        $replayId = $this->replayer()->replay($originalId);
        $this->worker()->drain(['internal']);

        $original = $this->runRow($originalId);
        $replay = $this->runRow($replayId);
        $this->assertSame('failed', $original['status']);
        $this->assertSame(
            [$originalId, $second['id'], '2', 'trigger', 'completed'],
            [$replay['replayOfRunId'], $replay['workflowVersionId'], (string) $replay['workflowVersion'],
                $replay['triggerNodeId'], $replay['status']]
        );
        $this->assertSame(
            [$original['eventName'], $original['entityId'], $original['projectId'], $original['chain']],
            [$replay['eventName'], $replay['entityId'], $replay['projectId'], $replay['chain']]
        );
        $this->assertSame(json_decode($original['inputs'], true), json_decode($replay['inputs'], true));
        $this->assertNotSame($original['eventId'], $replay['eventId']);
        $this->assertSame(['trigger', 'v2-done'], array_column($this->steps($replayId), 'nodeId'));
    }

    /**
     * Acceptance (Workflows D-020): each run that cannot be replayed on the workflow as it is now is refused with 422,
     * and starts nothing.
     *
     * @return void
     */
    public function testAReplayIsRefusedWhenTheRunOrTheWorkflowDoesNotAllowIt()
    {
        $workflowId = $this->askThenEnd('wf-replay-no');
        $this->workflows[$workflowId]['scope'] = [$this->project];
        $open = $this->runRowFor($workflowId, 'waiting');
        $ended = $this->runRowFor($workflowId, 'completed');

        $this->assertReplayRefused($open, 422, 'still open');

        $this->workflows[$workflowId]['scope'] = ['another-project'];
        $this->assertReplayRefused($ended, 422, 'scope');
        $this->workflows[$workflowId]['scope'] = [$this->project];

        $this->workflows[$workflowId]['status'] = WorkflowStatus::DISABLED;
        $this->assertReplayRefused($ended, 422, 'not Active');
        $this->workflows[$workflowId]['status'] = WorkflowStatus::ACTIVE;

        $this->publish($workflowId, [
            $this->node('trigger', 'trigger', 'issue.created'),
            $this->node('done', 'action', 'end'),
        ], [['trigger', 'next', 'done']]);
        $this->assertReplayRefused($ended, 422, 'another kind');

        $this->publish($workflowId, [
            $this->node('start', 'trigger', 'issue.status.changed'),
            $this->node('done', 'action', 'end'),
        ], [['start', 'next', 'done']]);
        $this->assertReplayRefused($ended, 422, 'not in the workflow\'s current version');

        $this->assertReplayRefused(create_guid(), 404, 'not found');
        $this->assertCount(2, $this->runsOf($workflowId));
    }

    /**
     * Acceptance (Workflows D-020): a run a sub-process called is replayed through its caller, not on its own.
     *
     * @return void
     */
    public function testACalledRunIsNotReplayed()
    {
        $workflowId = $this->workflow('wf-replay-called', [
            $this->node('trigger', 'trigger', 'called'),
            $this->node('done', 'action', 'end'),
        ], [['trigger', 'next', 'done']]);
        $this->workflows[$workflowId]['scope'] = [$this->project];

        $this->assertReplayRefused($this->runRowFor($workflowId, 'completed'), 422, 'sub-process');
    }

    /**
     * @param string $runId
     * @param int    $code
     * @param string $reason A part of the refusal's message
     * @return void
     */
    private function assertReplayRefused(string $runId, int $code, string $reason): void
    {
        try {
            $this->replayer()->replay($runId);
            $this->fail('The replay of ' . $runId . ' was not refused (' . $reason . ').');
        } catch (RunReplayRefusal $refusal) {
            $this->assertSame($code, $refusal->getCode());
            $this->assertStringContainsString($reason, $refusal->getMessage());
        }
    }

    /**
     * @return RunReplay
     */
    private function replayer(): RunReplay
    {
        return new RunReplay(
            $this->db,
            new PostgresJobQueue($this->db, new RuntimeConfig()),
            $this->graph(),
            $this->versions
        );
    }

    /**
     * Acceptance (Workflows D-008, Runtime D-003): a retryable failure is retried by the runtime first, writing no
     * step; once the job is on its last attempt the step fails with the class `retryable` and takes its error port.
     *
     * @return void
     */
    public function testARetryableFailureIsRetriedFirstAndTakesItsPortOnTheLastAttempt()
    {
        $runId = $this->failingRun('wf-err-retry', 'create_issue', ['error:retryable' => 'handle']);

        $this->worker()->drain(['internal']);

        $this->assertSame('running', $this->runRow($runId)['status']);
        $this->assertNull($this->stepAt($runId, 'boom'), 'a retried attempt journals nothing');
        $job = $this->jobsOf($runId)[0];
        $this->assertSame(['queued', 1], [$job['status'], (int) $job['attempts']]);

        // The job's next attempt is its last, and due now.
        $this->db->execute(
            'UPDATE jobs SET attempts = "maxAttempts" - 1, "dueAt" = NOW() - INTERVAL \'1 second\' WHERE id = ?',
            [$job['id']]
        );
        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $boom = $this->stepAt($runId, 'boom');
        $this->assertSame(['failed', 'error:retryable'], [$boom['status'], $boom['port']]);
        $this->assertSame(
            [['class' => 'retryable', 'message' => 'The step failed unexpectedly.']],
            self::$errorsSeen,
            'an unexpected error\'s own message stays in the log'
        );
    }

    /**
     * Acceptance (Workflows D-009): two completed steps with compensation, then a failure no error port catches: the
     * run compensates, the two compensations run in reverse order, each reading the outputs of the step it undoes as
     * `compensated`; a step without compensation is skipped, and the run ends failed with the error that started it.
     *
     * @return void
     */
    public function testCompensationsRunInReverseOrderAndTheRunEndsFailed()
    {
        $runId = $this->compensatedRun('wf-saga', 'assign');
        $this->worker()->drain(['internal']);

        $run = $this->runRow($runId);
        $this->assertSame(['failed', 'The branch failed.'], [$run['status'], $run['error']]);
        $this->assertNotNull($run['finishedAt']);
        $this->assertSame(
            [null, null, ['assigned' => 'second'], ['assigned' => 'first']],
            self::$compensatedSeen,
            'the steps ran, then their compensations latest first'
        );
        $compensating = ['status' => 'compensating', 'error' => 'The branch failed.', 'finishedAt' => null];
        $this->assertSame(
            [$compensating, $compensating],
            array_slice(self::$runsSeen, 2),
            'the run compensates, unfinished, while the compensations run'
        );
        $order = array_column(array_filter($this->steps($runId), function (array $step) {
            return in_array($step['nodeId'], ['boom', 'undoB', 'undoBEnd', 'undoA', 'undoAEnd'], true);
        }), 'nodeId');
        $this->assertSame(['boom', 'undoB', 'undoBEnd', 'undoA', 'undoAEnd'], array_values($order));
        $this->assertSame('completed', $this->stepAt($runId, 'undoA')['status']);
        $this->assertSame([], $this->jobsOf($runId));
        $statuses = array_count_values(array_column($this->tokensOf($runId), 'status'));
        $this->assertSame(['done' => 2, 'failed' => 1], [
            'done' => $statuses['done'] ?? 0,
            'failed' => $statuses['failed'] ?? 0,
        ], 'each compensation\'s token is done; the failed step\'s token failed');
    }

    /**
     * Acceptance (Workflows D-009): a failing compensation is journaled and the next compensation still runs.
     *
     * @return void
     */
    public function testAFailingCompensationDoesNotStopTheOthers()
    {
        $runId = $this->compensatedRun('wf-saga-fail', 'notify');

        $this->worker()->drain(['internal']);

        $this->assertSame(['failed', 'The branch failed.'], [
            $this->runRow($runId)['status'],
            $this->runRow($runId)['error'],
        ]);
        $this->assertSame('failed', $this->stepAt($runId, 'undoB')['status']);
        $this->assertNull($this->stepAt($runId, 'undoBEnd'));
        $this->assertSame('completed', $this->stepAt($runId, 'undoA')['status']);
        $this->assertSame([null, null, ['assigned' => 'first']], self::$compensatedSeen);
    }

    /**
     * Workflows D-009: recovery takes on a compensating run like a running one; with no active token it has no
     * compensation left, so it is failed with the error that started it.
     *
     * @return void
     */
    public function testACompensatingRunWithNoActiveTokenIsFailedByRecovery()
    {
        $runId = $this->runRowFor($this->askThenEnd('wf-saga-settle'), 'compensating');
        $this->db->execute('UPDATE workflow_runs SET error = ? WHERE id = ?', ['The branch failed.', $runId]);
        $tokens = new RunTokens($this->db);
        $tokens->end($tokens->open($runId, 'done'));
        $recovery = new StuckRunRecovery($this->db, new PostgresJobQueue($this->db, new RuntimeConfig()), $this->versions);

        $later = new \DateTimeImmutable('+' . (StuckRunRecovery::QUIET_SECONDS + 60) . ' seconds');
        $this->assertSame(
            [['id' => $runId, 'status' => StuckRunRecovery::SETTLED]],
            $this->recovered($recovery->recover($later), $runId)
        );
        $this->assertSame(['failed', 'The branch failed.'], [
            $this->runRow($runId)['status'],
            $this->runRow($runId)['error'],
        ]);
    }

    /**
     * Workflows D-009: when the job of a compensation is dead, recovery fails that compensation's token and starts
     * the next one; the run then fails with the error that started the compensation, not the dead job's.
     *
     * @return void
     */
    public function testADeadCompensationJobStartsTheNextCompensation()
    {
        $runId = $this->compensatedRun('wf-saga-dead', 'assign');
        $this->worker()->drain(['internal']);
        // Set the run back to where the job of undoB died before journaling: undoA not started yet.
        $undoBToken = $this->stepAt($runId, 'undoB')['tokenId'];
        $undoAToken = $this->stepAt($runId, 'undoA')['tokenId'];
        $this->db->execute(
            'DELETE FROM workflow_run_steps WHERE "tokenId" IN (?, ?)',
            [$undoAToken, $undoBToken]
        );
        $this->db->execute('DELETE FROM run_tokens WHERE id = ?', [$undoAToken]);
        $this->db->execute(
            'UPDATE run_tokens SET status = ?, "nodeId" = ? WHERE id = ?',
            [TokenStatus::ACTIVE, 'undoB', $undoBToken]
        );
        $this->db->execute(
            'UPDATE workflow_runs SET status = ?, "finishedAt" = NULL WHERE id = ?',
            ['compensating', $runId]
        );
        $queue = new PostgresJobQueue($this->db, new RuntimeConfig());
        $sequence = (new RunSequence($this->db))->next($runId);
        $this->db->begin();
        (new WorkflowStepQueue($queue))->queue('assign', $runId, 'undoB', $sequence, $sequence, null, $undoBToken);
        $this->db->commit();
        $this->db->execute(
            'UPDATE jobs SET status = ?, "lastError" = ? WHERE "runId" = ? AND "idempotencyKey" = ?',
            ['dead', 'boom', $runId, $runId . ':' . $sequence]
        );
        self::$compensatedSeen = [];

        $later = new \DateTimeImmutable('+' . (StuckRunRecovery::QUIET_SECONDS + 60) . ' seconds');
        $this->assertSame(
            [['id' => $runId, 'status' => StuckRunRecovery::QUEUED]],
            $this->recovered((new StuckRunRecovery($this->db, $queue, $this->versions))->recover($later), $runId)
        );
        $undoB = array_values(array_filter($this->tokensOf($runId), function (array $token) use ($undoBToken) {
            return $token['id'] === $undoBToken;
        }));
        $this->assertSame(TokenStatus::FAILED, $undoB[0]['status']);
        $this->worker()->drain(['internal']);

        $this->assertSame(['failed', 'The branch failed.'], [
            $this->runRow($runId)['status'],
            $this->runRow($runId)['error'],
        ]);
        $this->assertSame('completed', $this->stepAt($runId, 'undoA')['status']);
        $this->assertNull($this->stepAt($runId, 'undoB'));
        $this->assertSame([['assigned' => 'first']], self::$compensatedSeen);
    }

    /**
     * Workflows D-009: a failed run that compensated is refused a retry with 422, since its steps were undone.
     *
     * @return void
     */
    public function testARunThatCompensatedCannotBeRetried()
    {
        $runId = $this->compensatedRun('wf-saga-retry', 'assign');
        $this->worker()->drain(['internal']);
        $this->assertSame('failed', $this->runRow($runId)['status']);

        $this->expectException(RunRetryRefusal::class);
        $this->expectExceptionCode(422);
        $this->retrier()->retry($runId);
    }

    /**
     * Workflows D-009: a compensating run can be cancelled; cancelling never compensates.
     *
     * @return void
     */
    public function testACompensatingRunCanBeCancelled()
    {
        $runId = $this->runRowFor($this->askThenEnd('wf-saga-cancel'), 'compensating');
        (new RunTokens($this->db))->open($runId, 'done', TokenStatus::ACTIVE);

        $this->assertTrue((new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig())))->cancel($runId));

        $this->assertSame('cancelled', $this->runRow($runId)['status']);
        $this->assertSame(['cancelled'], array_column($this->tokensOf($runId), 'status'));
    }

    /**
     * Acceptance (Workflows D-011): a sub-process launches a run of the called workflow, in the calling run's chain
     * one level deeper, waits for it, and goes on by `done` with the outputs the called trigger declares.
     *
     * @return void
     */
    public function testASubProcessRunsTheCalledWorkflowAndMapsItsOutputsBack()
    {
        $child = $this->calledWorkflow('wf-called', [$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $runId = $this->callingRun($child);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $sub = $this->stepAt($runId, 'sub');
        $this->assertSame('done', $sub['port']);
        $outputs = json_decode($sub['outputs'], true);
        $this->assertSame('Hi Bug Issue', $outputs['greeting']);
        $children = $this->runsOf($child);
        $this->assertCount(1, $children);
        $this->assertSame($children[0]['id'], $outputs['call']['runId']);
        $this->assertSame('completed', $children[0]['status']);
        $this->assertSame('called', $children[0]['eventName']);
        $this->assertSame($sub['id'], $children[0]['eventId']);
        $this->assertSame($runId, $children[0]['parentRunId']);
        $this->assertSame($runId, $children[0]['chain']);
        $this->assertSame(1, (int) $children[0]['depth']);
        $this->assertSame(['title' => 'Bug Issue'], json_decode($children[0]['inputs'], true)['inputs']);
        $this->assertNotNull($this->stepAt($runId, 'ok'));
        $this->assertNull($this->stepAt($runId, 'bad'));
    }

    /**
     * Acceptance: a called run that fails takes the sub-process's `failed` port, with the failure as `error.message`.
     *
     * @return void
     */
    public function testAFailedCalledRunTakesTheFailedPort()
    {
        $child = $this->calledWorkflow('wf-called', [
            $this->node('boom', 'action', 'notify'),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'boom'], ['boom', 'next', 'end']]);
        $runId = $this->callingRun($child);

        $this->worker()->drain(['internal']);

        $this->assertSame('failed', $this->runsOf($child)[0]['status']);
        $this->assertSame('completed', $this->runRow($runId)['status']);
        $sub = $this->stepAt($runId, 'sub');
        $this->assertSame('failed', $sub['port']);
        $this->assertSame('The branch failed.', json_decode($sub['outputs'], true)['error']['message']);
        $this->assertNotNull($this->stepAt($runId, 'bad'));
        $this->assertNull($this->stepAt($runId, 'ok'));
    }

    /**
     * Acceptance: the called workflow runs the version that was active when the calling run started, recorded in
     * `pins`; publishing a new version while the caller is in flight does not change it.
     *
     * @return void
     */
    public function testPublishingANewCalledVersionDoesNotChangeARunInFlight()
    {
        $child = $this->calledWorkflow('wf-called', [$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $first = $this->versions->latest($child);
        $runId = $this->callingRun($child);
        $this->publish($child, [
            $this->calledTrigger(['greeting' => 'Version two']),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'end']]);

        $this->worker()->drain(['internal']);

        $pins = json_decode($this->runRow($runId)['pins'], true);
        $this->assertSame($first['id'], $pins[$child]['id']);
        $this->assertSame($first['id'], $this->runsOf($child)[0]['workflowVersionId']);
        $this->assertSame('Hi Bug Issue', json_decode($this->stepAt($runId, 'sub')['outputs'], true)['greeting']);
    }

    /**
     * Acceptance: the depth rule of D-003 counts the called run; a call deeper than the configured depth fails the
     * sub-process step (no error port: the run fails) and starts nothing.
     *
     * @return void
     */
    public function testACallDeeperThanTheConfiguredDepthIsRefused()
    {
        $child = $this->calledWorkflow('wf-called', [$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $runId = $this->callingRun(
            $child,
            ['type' => 'run', 'id' => create_guid(), 'chain' => [], 'depth' => CascadeLimits::maxDepth()]
        );

        $this->worker()->drain(['internal']);

        $run = $this->runRow($runId);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('(depth)', (string) $run['error']);
        $this->assertSame([], $this->runsOf($child));
    }

    /**
     * Acceptance: cancelling the calling run cancels the run it waits for, and that run's tokens.
     *
     * @return void
     */
    public function testCancellingTheCallerCancelsTheCalledRun()
    {
        $runId = $this->waitingCall();
        $childId = $this->runsOf('wf-called')[0]['id'];

        $this->assertTrue((new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig())))->cancel($runId));

        $this->assertSame('cancelled', $this->runRow($runId)['status']);
        $this->assertSame('cancelled', $this->runRow($childId)['status']);
        $this->assertSame(['cancelled'], array_values(array_unique(array_column($this->tokensOf($childId), 'status'))));
    }

    /**
     * A called run cancelled on its own resumes its caller by `failed`.
     *
     * @return void
     */
    public function testCancellingTheCalledRunFailsTheSubProcess()
    {
        $runId = $this->waitingCall();
        $childId = $this->runsOf('wf-called')[0]['id'];

        $this->assertTrue((new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig())))->cancel($childId));
        $this->worker(true)->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $sub = $this->stepAt($runId, 'sub');
        $this->assertSame('failed', $sub['port']);
        $this->assertSame(SubProcessReturn::CANCELLED_MESSAGE, json_decode($sub['outputs'], true)['error']['message']);
    }

    /**
     * A calling run waiting for a called run that waits at an ask_user step.
     *
     * @return string The calling run's id
     */
    private function waitingCall(): string
    {
        $child = $this->calledWorkflow('wf-called', [
            $this->node('ask', 'actor', 'ask_user'),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'end'], ['ask', 'reassigned', 'end']]);
        $runId = $this->callingRun($child);
        $this->worker(true)->drain(['internal']);
        $this->assertSame('waiting', $this->runRow($runId)['status']);
        $this->assertSame('waiting', $this->runsOf($child)[0]['status']);

        return $runId;
    }

    /**
     * Publish a workflow that starts with a called trigger taking `title` and handing back `greeting`, in this
     * test's project.
     *
     * @param string  $name
     * @param array[] $nodes The nodes after the trigger
     * @param array[] $edges
     * @return string The workflow's id
     */
    private function calledWorkflow(string $name, array $nodes, array $edges): string
    {
        $id = $this->workflow($name, array_merge([$this->calledTrigger(['greeting' => 'Hi {inputs.title}'])], $nodes), $edges);
        $this->workflows[$id]['scope'] = [$this->project];

        return $id;
    }

    /**
     * @param array $outputs
     * @return array A called trigger node taking `title`
     */
    private function calledTrigger(array $outputs): array
    {
        return ['config' => ['inputs' => ['title'], 'outputs' => $outputs]] + $this->node('trigger', 'trigger', 'called');
    }

    /**
     * Start a run of a workflow that calls the given one (`sub`, passing title `Bug {resource.type}`), going on to
     * `ok` when it is done and `bad` when it failed. Only the dispatcher lane is drained.
     *
     * @param string     $calledId
     * @param array|null $origin The event's origin; a person's when null
     * @return string The calling run's id
     */
    private function callingRun(string $calledId, ?array $origin = null): string
    {
        $eventName = 'issue.status.changed';
        $sub = ['config' => ['workflowId' => $calledId, 'inputs' => ['title' => 'Bug {resource.type}']]]
            + $this->node('sub', 'flow', 'sub_process');
        $id = $this->workflow('wf-caller', [
            $this->node('trigger', 'trigger', $eventName),
            $sub,
            $this->node('ok', 'action', 'end'),
            $this->node('bad', 'action', 'end'),
        ], [['trigger', 'next', 'sub'], ['sub', 'done', 'ok'], ['sub', 'failed', 'bad']]);
        $this->triggers[$eventName][] = [$id, 'trigger'];
        $this->appendEvent($eventName, $origin ?? ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);

        return $this->runsOf('wf-caller')[0]['id'];
    }

    /**
     * Acceptance (Workflows D-012): a sequential loop runs the called workflow once per item, one at a time, each
     * child receiving `item` and `index`, and goes on by `done` with the children's outputs in item order.
     *
     * @return void
     */
    public function testASequentialLoopRunsOneChildPerItemInOrder()
    {
        $child = $this->eachWorkflow([$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $runId = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => 'sequential']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $loop = $this->stepAt($runId, 'loop');
        $this->assertSame('done', $loop['port']);
        $outputs = json_decode($loop['outputs'], true);
        $this->assertSame([['got' => 'a@0'], ['got' => 'b@1'], ['got' => 'c@2']], $outputs['outputs']);
        $this->assertSame(3, $outputs['loop']['count']);
        $this->assertArrayNotHasKey('items', $outputs['loop']);
        $children = $this->runsOf($child);
        $this->assertCount(3, $children);
        $this->assertSame(['completed'], array_values(array_unique(array_column($children, 'status'))));
        $this->assertSame([$runId], array_values(array_unique(array_column($children, 'parentRunId'))));
        $this->assertNotNull($this->stepAt($runId, 'ok'));
        $this->assertNull($this->stepAt($runId, 'bad'));
    }

    /**
     * Acceptance: a parallel loop runs every item and goes on by `done` with the outputs in item order.
     *
     * @return void
     */
    public function testAParallelLoopRunsEveryItem()
    {
        $child = $this->eachWorkflow([$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $runId = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => 'parallel']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $loop = $this->stepAt($runId, 'loop');
        $this->assertSame('done', $loop['port']);
        $this->assertSame(
            [['got' => 'a@0'], ['got' => 'b@1'], ['got' => 'c@2']],
            json_decode($loop['outputs'], true)['outputs']
        );
        $this->assertCount(3, $this->runsOf($child));
    }

    /**
     * Sequential keeps one child run in flight; parallel keeps up to maxParallel, capped by the configured maximum.
     *
     * @return void
     */
    public function testALoopKeepsItsBoundOfChildRunsInFlight()
    {
        $child = $this->eachWorkflow([
            $this->node('ask', 'actor', 'ask_user'),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'end'], ['ask', 'reassigned', 'end']]);
        $sequential = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => 'sequential']);
        $this->worker(true)->drain(['internal']);
        $this->assertSame('waiting', $this->runRow($sequential)['status']);
        $this->assertCount(1, $this->runsOf($child));

        $parallel = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => 'parallel', 'maxParallel' => 5]);
        $this->worker(true)->drain(['internal']);
        $this->assertSame('waiting', $this->runRow($parallel)['status']);
        // Two more: the worker's maximum in flight is 2.
        $this->assertCount(3, $this->runsOf($child));
    }

    /**
     * Acceptance: a loop over an empty list goes straight on by `done`, starting no child run.
     *
     * @return void
     */
    public function testALoopOverAnEmptyListGoesStraightToDone()
    {
        $child = $this->eachWorkflow([$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $runId = $this->loopRun($child, [], ['mode' => 'parallel']);

        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $loop = $this->stepAt($runId, 'loop');
        $this->assertSame('done', $loop['port']);
        $this->assertSame([], json_decode($loop['outputs'], true)['outputs']);
        $this->assertSame([], $this->runsOf($child));
        $this->assertNotNull($this->stepAt($runId, 'ok'));
    }

    /**
     * Acceptance: more items than the configured limit fail the step before any child run starts.
     *
     * @return void
     */
    public function testALoopOverTheItemLimitFailsBeforeAnyChildStarts()
    {
        $child = $this->eachWorkflow([$this->node('end', 'action', 'end')], [['trigger', 'next', 'end']]);
        $runId = $this->loopRun($child, ['a', 'b', 'c', 'd'], ['mode' => 'sequential']);

        $this->worker(false, 3)->drain(['internal']);

        $run = $this->runRow($runId);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('at most 3 may run', (string) $run['error']);
        $this->assertSame([], $this->runsOf($child));
    }

    /**
     * Acceptance: one failed child takes the loop's `failed` port once the others finished, with their outputs.
     *
     * @return void
     */
    public function testOneFailedChildTakesTheFailedPortAfterTheOthersFinish()
    {
        $filter = ['config' => ['conditions' => [['field' => 'inputs.item', 'operator' => 'equals', 'value' => 'b']]]]
            + $this->node('pick', 'condition', 'filter');
        $child = $this->eachWorkflow([
            $filter,
            $this->node('boom', 'action', 'notify'),
            $this->node('end', 'action', 'end'),
            $this->node('fine', 'action', 'end'),
        ], [['trigger', 'next', 'pick'], ['pick', 'pass', 'boom'], ['boom', 'next', 'end'], ['pick', 'fail', 'fine']]);
        foreach (['sequential', 'parallel'] as $mode) {
            $runId = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => $mode]);

            $this->worker()->drain(['internal']);

            $loop = $this->stepAt($runId, 'loop');
            $this->assertSame('failed', $loop['port'], $mode);
            $outputs = json_decode($loop['outputs'], true);
            $this->assertSame([['got' => 'a@0'], null, ['got' => 'c@2']], $outputs['outputs'], $mode);
            $this->assertStringStartsWith('1 of 3 items failed; item 1:', $outputs['error']['message'], $mode);
            $this->assertNotNull($this->stepAt($runId, 'bad'), $mode);
        }
        $this->assertCount(6, $this->runsOf($child));
    }

    /**
     * Cancelling the run of a loop cancels its child runs in flight.
     *
     * @return void
     */
    public function testCancellingALoopRunCancelsItsChildren()
    {
        $child = $this->eachWorkflow([
            $this->node('ask', 'actor', 'ask_user'),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'end'], ['ask', 'reassigned', 'end']]);
        $runId = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => 'parallel']);
        $this->worker(true)->drain(['internal']);

        $this->assertTrue((new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig())))->cancel($runId));

        $this->assertSame('cancelled', $this->runRow($runId)['status']);
        $this->assertSame(['cancelled'], array_values(array_unique(array_column($this->runsOf($child), 'status'))));
    }

    /**
     * A child's end delivered twice is recorded once: the second delivery launches no other child and leaves the
     * loop's results and next item as they were.
     *
     * @return void
     */
    public function testALoopRecordsAChildsEndOnce()
    {
        $runId = $this->waitingSequentialLoop();
        $stepId = $this->stepAt($runId, 'loop')['id'];
        $launched = [];
        $progress = new LoopProgress($this->db, $this->stubLauncher($launched));

        $this->db->begin();
        $this->assertNull($progress->childEnded($stepId, 0, true, ['got' => 'a@0'], ''));
        $after = json_decode($this->stepAt($runId, 'loop')['outputs'], true)['loop'];
        $this->assertNull($progress->childEnded($stepId, 0, false, [], 'late'));

        $this->assertSame([1], $launched);
        $loop = json_decode($this->stepAt($runId, 'loop')['outputs'], true)['loop'];
        $this->assertSame($after['results'], $loop['results']);
        $this->assertSame(['outputs' => ['got' => 'a@0']], $loop['results'][0]);
        $this->assertSame(2, $loop['next']);
    }

    /**
     * A next child that cannot be launched counts as a failed item and the loop tries the following one, so a loop
     * whose launches all fail still ends by `failed` rather than waiting forever.
     *
     * @return void
     */
    public function testALoopWhoseNextChildCannotStartStillEnds()
    {
        $runId = $this->waitingSequentialLoop();
        $stepId = $this->stepAt($runId, 'loop')['id'];
        $launched = [];
        $progress = new LoopProgress($this->db, $this->stubLauncher($launched, true));

        $this->db->begin();
        $answer = $progress->childEnded($stepId, 0, true, ['got' => 'a@0'], '');

        $this->assertSame([1, 2], $launched);
        $this->assertSame('failed', $answer[0]);
        $this->assertSame([['got' => 'a@0'], null, null], $answer[1]['outputs']);
        $this->assertStringStartsWith(
            "2 of 3 items failed; item 1: The item's run could not be started: refused",
            $answer[1]['error']['message']
        );
        $this->assertArrayNotHasKey('call', json_decode($this->stepAt($runId, 'loop')['outputs'], true)['loop']);
    }

    /**
     * A sequential loop over a, b and c whose first child waits on an ask_user step.
     *
     * @return string The loop run's id
     */
    private function waitingSequentialLoop(): string
    {
        $child = $this->eachWorkflow([
            $this->node('ask', 'actor', 'ask_user'),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'end'], ['ask', 'reassigned', 'end']]);
        $runId = $this->loopRun($child, ['a', 'b', 'c'], ['mode' => 'sequential']);
        $this->worker(true)->drain(['internal']);
        $this->assertSame('waiting', $this->runRow($runId)['status']);

        return $runId;
    }

    /**
     * A launcher that records the index of each child it is asked to call, and refuses them when told to.
     *
     * @param  int[] $launched
     * @param  bool  $refuses
     * @return RunLauncher
     */
    private function stubLauncher(array &$launched, bool $refuses = false): RunLauncher
    {
        return new class ($this->db, new PostgresJobQueue($this->db, new RuntimeConfig()), $launched, $refuses) extends RunLauncher {
            /** @var int[] */
            private $launched;
            /** @var bool */
            private $refuses;

            public function __construct($db, $jobs, array &$launched, bool $refuses)
            {
                parent::__construct($db, $jobs);
                $this->launched = &$launched;
                $this->refuses = $refuses;
            }

            public function call(array $run, $traceparent = null)
            {
                $this->launched[] = $run['inputs'][SubProcessCall::KEY]['index'] ?? null;
                if ($this->refuses) {
                    throw new \RuntimeException('refused');
                }

                return 'stub-run';
            }
        };
    }

    /**
     * Publish a workflow that starts with a called trigger taking `item` and `index` and handing back
     * `got` (`<item>@<index>`), in this test's project.
     *
     * @param array[] $nodes The nodes after the trigger
     * @param array[] $edges
     * @return string The workflow's id
     */
    private function eachWorkflow(array $nodes, array $edges): string
    {
        $trigger = ['config' => ['inputs' => ['item', 'index'], 'outputs' => ['got' => '{inputs.item}@{inputs.index}']]]
            + $this->node('trigger', 'trigger', 'called');
        $id = $this->workflow('wf-each', array_merge([$trigger], $nodes), $edges);
        $this->workflows[$id]['scope'] = [$this->project];

        return $id;
    }

    /**
     * Start a run of a workflow that loops over the event's `resource.items` (`loop`), calling the given workflow,
     * going on to `ok` when it is done and `bad` when it failed. Only the dispatcher lane is drained.
     *
     * @param string $calledId
     * @param array  $items
     * @param array  $config The loop's mode and maxParallel
     * @return string The calling run's id
     */
    private function loopRun(string $calledId, array $items, array $config): string
    {
        $eventName = 'issue.status.changed';
        $loop = ['config' => ['items' => '{resource.items}', 'workflowId' => $calledId] + $config]
            + $this->node('loop', 'flow', 'loop_over');
        $before = count($this->runsOf('wf-looper'));
        if (!isset($this->workflows['wf-looper' . $this->suffix()])) {
            $id = $this->workflow('wf-looper', [
                $this->node('trigger', 'trigger', $eventName),
                $loop,
                $this->node('ok', 'action', 'end'),
                $this->node('bad', 'action', 'end'),
            ], [['trigger', 'next', 'loop'], ['loop', 'done', 'ok'], ['loop', 'failed', 'bad']]);
            $this->triggers[$eventName][] = [$id, 'trigger'];
        } else {
            $id = 'wf-looper' . $this->suffix();
            $this->publish($id, [
                $this->node('trigger', 'trigger', $eventName),
                $loop,
                $this->node('ok', 'action', 'end'),
                $this->node('bad', 'action', 'end'),
            ], [['trigger', 'next', 'loop'], ['loop', 'done', 'ok'], ['loop', 'failed', 'bad']]);
        }
        $person = ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0];
        $this->appendEvent($eventName, $person, ['items' => $items]);
        $this->worker()->drain(['dispatcher']);

        return $this->runsOf('wf-looper')[$before]['id'];
    }

    /**
     * A run of a workflow started by its event: trigger, `a` and `b` (assign, outputs `assigned` first and second),
     * `c` (set_status, no compensation), then `boom` (notify, fails with no error port) and its end. `a` and `b` have
     * compensation paths `undoA` (assign) and `undoB` (of the kind given), each to its own end.
     *
     * @param string $name
     * @param string $undoBKind The kind of b's compensation: assign, or notify to fail it
     * @return string The run's id, with its first step job queued
     */
    private function compensatedRun(string $name, string $undoBKind): string
    {
        $eventName = 'issue.status.changed';
        $assign = function (string $id, string $assignee): array {
            return ['config' => ['assigneeId' => $assignee]] + $this->node($id, 'action', 'assign');
        };
        $nodes = [
            $this->node('trigger', 'trigger', $eventName),
            $assign('a', 'first'),
            $assign('b', 'second'),
            $this->node('c', 'action', 'set_status'),
            $this->node('boom', 'action', 'notify'),
            $this->node('done', 'action', 'end'),
            $this->node('undoA', 'action', 'assign'),
            $this->node('undoAEnd', 'action', 'end'),
            $this->node('undoB', 'action', $undoBKind),
            $this->node('undoBEnd', 'action', 'end'),
        ];
        $edges = [
            ['trigger', 'next', 'a'],
            ['a', 'next', 'b'],
            ['b', 'next', 'c'],
            ['c', 'next', 'boom'],
            ['boom', 'next', 'done'],
            ['a', 'compensate', 'undoA'],
            ['undoA', 'next', 'undoAEnd'],
            ['b', 'compensate', 'undoB'],
            ['undoB', 'next', 'undoBEnd'],
        ];
        $id = $this->workflow($name, $nodes, $edges);
        $this->triggers[$eventName][] = [$id, 'trigger'];
        $this->appendEvent($eventName, ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);

        return $this->runsOf($name)[0]['id'];
    }

    /**
     * A run of a workflow started by its event: trigger, then `boom`, an action of the kind that fails (notify: not
     * retryable; create_wiki: needs attention; create_issue: retryable), whose `next` ends the run and whose error
     * ports lead to `handle` (add_comment, which records the `error` it reads) or `other` (set_field), each then
     * ending.
     *
     * @param string $name
     * @param string $kind   The failing action's kind
     * @param array  $ports  error port => handle or other
     * @param bool   $twice  Whether `handle` leads to `later`, a second add_comment, before ending
     * @return string The run's id, with its first step job queued
     */
    private function failingRun(string $name, string $kind, array $ports, bool $twice = false): string
    {
        $eventName = 'issue.status.changed';
        $nodes = [
            $this->node('trigger', 'trigger', $eventName),
            $this->node('boom', 'action', $kind),
            $this->node('handle', 'action', 'add_comment'),
            $this->node('other', 'action', 'set_field'),
            $this->node('done', 'action', 'end'),
        ];
        $edges = [['trigger', 'next', 'boom'], ['boom', 'next', 'done'], ['other', 'next', 'done']];
        if ($twice) {
            $nodes[] = $this->node('later', 'action', 'add_comment');
            $edges[] = ['handle', 'next', 'later'];
            $edges[] = ['later', 'next', 'done'];
        } else {
            $edges[] = ['handle', 'next', 'done'];
        }
        foreach ($ports as $port => $to) {
            $edges[] = ['boom', $port, $to];
        }
        $id = $this->workflow($name, $nodes, $edges);
        $this->triggers[$eventName][] = [$id, 'trigger'];
        $this->appendEvent($eventName, ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);

        return $this->runsOf($name)[0]['id'];
    }

    /**
     * @param string $runId
     * @param string $nodeId
     * @return array|null The run's step at the node, null when it took none
     */
    private function stepAt(string $runId, string $nodeId): ?array
    {
        foreach ($this->steps($runId) as $step) {
            if ($step['nodeId'] === $nodeId) {
                return $step;
            }
        }

        return null;
    }

    /**
     * @param string $runId
     * @return int How often the run took its join on: arrivals that wait are journaled as `arrived`
     */
    private function joinsTaken(string $runId): int
    {
        return count(array_filter($this->steps($runId), function (array $step) {
            return $step['nodeId'] === 'join' && $step['status'] === 'completed';
        }));
    }

    /**
     * @param string $nodeId
     * @param string[] $nodes
     * @return int How often the node is in the path
     */
    private function timesIn(string $nodeId, array $nodes): int
    {
        return count(array_keys($nodes, $nodeId, true));
    }

    /**
     * A run of a workflow started by its event: trigger, a parallel split into the branches, each one step into a
     * join, then end. A branch `ask` asks the user, `boom` is an action that fails, any other sets a field.
     *
     * @param string   $name
     * @param array    $join     The join's config
     * @param string[] $branches
     * @return string The run's id, with its first step job queued
     */
    private function parallelRun(string $name, array $join, array $branches = ['a', 'b']): string
    {
        $eventName = 'issue.status.changed';
        $nodes = [$this->node('trigger', 'trigger', $eventName), $this->node('split', 'flow', 'parallel_split')];
        $edges = [['trigger', 'next', 'split']];
        foreach ($branches as $branch) {
            if ($branch === 'ask') {
                $nodes[] = $this->node('ask', 'actor', 'ask_user');
                $edges[] = ['ask', 'replied', 'join'];
            } else {
                $nodes[] = $this->node($branch, 'action', $branch === 'boom' ? 'notify' : 'set_field');
                $edges[] = [$branch, 'next', 'join'];
            }
            $edges[] = ['split', 'out', $branch];
        }
        $nodes[] = ['config' => $join] + $this->node('join', 'flow', 'join');
        $nodes[] = $this->node('done', 'action', 'end');
        $edges[] = ['join', 'done', 'done'];
        $id = $this->workflow($name, $nodes, $edges);
        $this->triggers[$eventName][] = [$id, 'trigger'];
        $this->appendEvent($eventName, ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]);
        $this->worker()->drain(['dispatcher']);

        return $this->runsOf($name)[0]['id'];
    }

    /**
     * @param string $runId
     * @return array[] The run's tokens, oldest first
     */
    private function tokensOf(string $runId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM run_tokens WHERE "runId" = ? ORDER BY "dateCreated", id',
            Enum::FETCH_ASSOC,
            [$runId]
        );
    }

    /**
     * A waiting run: trigger and ask journaled, the ask step waiting for user-ada on an issue.
     *
     * @param string $workflowId
     * @param bool   $pinned     Whether the run is pinned to the workflow's latest version
     * @return string[] [runId, the ask step's id]
     */
    private function waitingRun(string $workflowId, bool $pinned = true): array
    {
        $runId = $this->runRowFor($workflowId, 'waiting', $pinned);
        $stepId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status, port, inputs, outputs,'
            . ' "startedAt", "dateCreated", "dateModified", deleted) VALUES'
            . ' (?, ?, 1, \'trigger\', \'trigger\', \'issue.status.changed\', \'completed\', \'next\', \'{}\', \'{}\', ?, ?, ?, false),'
            . ' (?, ?, 2, \'ask\', \'actor\', \'ask_user\', \'waiting\', NULL, \'{}\', \'{}\', ?, ?, ?, false)',
            [create_guid(), $runId, $now, $now, $now, $stepId, $runId, $now, $now, $now]
        );
        $this->db->execute(
            'INSERT INTO workflow_actor_steps (id, "runId", "workflowId", "nodeId", kind, "actorUserId", "projectId",'
            . ' "entityType", "entityId", status, "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, \'ask\', \'ask_user\', \'user-ada\', ?, \'issue\', ?, \'pending\', ?, ?, false)',
            [$stepId, $runId, $workflowId, $this->project, $runId, $now, $now]
        );

        return [$runId, $stepId];
    }

    /**
     * A run waiting on a 'Run agent' step, with the step's deadline timers queued as the step job queues them.
     *
     * @param string $workflowId
     * @param string $status   The actor step's status
     * @param string $claimBy
     * @param string $finishBy
     * @param bool   $timers   Whether the step's timers are queued
     * @return string[] [runId, the agent step's id]
     */
    private function agentWaitingRun(
        string $workflowId,
        string $status,
        string $claimBy,
        string $finishBy,
        bool $timers = true
    ): array {
        $runId = $this->runRowFor($workflowId, 'waiting');
        $stepId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status, port, inputs, outputs,'
            . ' "startedAt", "dateCreated", "dateModified", deleted) VALUES'
            . ' (?, ?, 1, \'trigger\', \'trigger\', \'issue.status.changed\', \'completed\', \'next\', \'{}\', \'{}\', ?, ?, ?, false),'
            . ' (?, ?, 2, \'agent\', \'actor\', \'run_agent\', \'waiting\', NULL, \'{}\', \'{}\', ?, ?, ?, false)',
            [create_guid(), $runId, $now, $now, $now, $stepId, $runId, $now, $now, $now]
        );
        $this->db->execute(
            'INSERT INTO workflow_actor_steps (id, "runId", "workflowId", "nodeId", kind, "actorUserId", "projectId",'
            . ' status, "claimBy", "finishBy", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, \'agent\', \'run_agent\', \'user-agent\', ?, ?, ?, ?, ?, ?, false)',
            [$stepId, $runId, $workflowId, $this->project, $status, $claimBy, $finishBy, $now, $now]
        );
        if ($timers) {
            $this->queueTimers(['id' => $stepId, 'runId' => $runId, 'claimBy' => $claimBy, 'finishBy' => $finishBy]);
        }

        return [$runId, $stepId];
    }

    /**
     * Queue a step's deadline timers in a transaction of their own, as the step job does in its.
     *
     * @param array $step
     * @return void
     */
    private function queueTimers(array $step): void
    {
        $this->db->begin();
        (new AgentStepTimers(new PostgresJobQueue($this->db, new RuntimeConfig())))->queue($step);
        $this->db->commit();
    }

    /**
     * A workflow: trigger, run an agent, end on `failed`.
     *
     * @param string $name
     * @return string The workflow's id
     */
    private function agentThenEnd(string $name): string
    {
        return $this->workflow($name, [
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('agent', 'actor', 'run_agent'),
            $this->node('done', 'action', 'end'),
        ], [['trigger', 'next', 'agent'], ['agent', 'failed', 'done']]);
    }

    /**
     * @param string $stepId
     * @return array
     */
    private function actorStep(string $stepId): array
    {
        return $this->db->fetchOne('SELECT * FROM workflow_actor_steps WHERE id = ?', Enum::FETCH_ASSOC, [$stepId]);
    }

    /**
     * @param string $stepId
     * @return string[] The statuses of the step's claim and finish timers
     */
    private function timerStatuses(string $stepId): array
    {
        $statuses = [];
        foreach ([AgentStepTimers::CLAIM_KIND, AgentStepTimers::FINISH_KIND] as $kind) {
            $statuses[] = $this->db->fetchColumn(
                'SELECT status FROM jobs WHERE "stepId" = ? AND kind = ? ORDER BY "createdAt" DESC LIMIT 1',
                [$stepId, $kind]
            );
        }

        return $statuses;
    }

    /**
     * @param string $workflowId
     * @param string $status
     * @param bool   $pinned     Whether the run is pinned to the workflow's latest version
     * @return string The run's id
     */
    private function runRowFor(string $workflowId, string $status, bool $pinned = true): string
    {
        $runId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $version = $this->versions->latest($workflowId);
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "workflowVersionId", "triggerNodeId",'
            . ' "projectId", depth, status, inputs, "startedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, \'trigger\', ?, 0, ?, ?, ?, ?, ?, false)',
            [
                $runId, $workflowId, $version['number'], $pinned ? $version['id'] : null, $this->project, $status,
                json_encode(['projectId' => $this->project]), $now, $now, $now,
            ]
        );

        return $runId;
    }

    /**
     * A workflow: trigger, ask the user, end on `replied`.
     *
     * @param string $name
     * @return string The workflow's id
     */
    private function askThenEnd(string $name): string
    {
        return $this->workflow($name, [
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('ask', 'actor', 'ask_user'),
            $this->node('done', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'done']]);
    }

    /**
     * A workflow started by the event that sets an issue's status (changing it) and ends.
     *
     * @param string $name
     * @param string $eventName
     * @return string
     */
    private function changesIssue(string $name, string $eventName): string
    {
        $id = $this->workflow($name, [
            $this->node('trigger', 'trigger', $eventName),
            $this->node('set', 'action', 'set_status'),
            $this->node('done', 'action', 'end'),
        ], [['trigger', 'next', 'set'], ['set', 'next', 'done']]);
        $this->triggers[$eventName][] = [$id, 'trigger'];

        return $id;
    }

    /**
     * A workflow started by the event that ends at once.
     *
     * @param string $name
     * @param string $eventName
     * @return string
     */
    private function endsAt(string $name, string $eventName): string
    {
        $id = $this->workflow($name, [
            $this->node('trigger', 'trigger', $eventName),
            $this->node('done', 'action', 'end'),
        ], [['trigger', 'next', 'done']]);
        $this->triggers[$eventName][] = [$id, 'trigger'];

        return $id;
    }

    /**
     * @param string  $name
     * @param array[] $nodes
     * @param array[] $edges [from, port, to]
     * @return string The workflow's id: the name with this test's suffix
     */
    private function workflow(string $name, array $nodes, array $edges): string
    {
        $id = $name . $this->suffix();
        $this->workflows[$id] = ['status' => WorkflowStatus::ACTIVE];
        $this->publish($id, $nodes, $edges);

        return $id;
    }

    /**
     * Publish a graph as the workflow's next version; the draft is the same graph.
     *
     * @param string  $workflowId
     * @param array[] $nodes
     * @param array[] $edges [from, port, to]
     * @return array The version: id, number
     */
    private function publish(string $workflowId, array $nodes, array $edges): array
    {
        $edges = array_map(function (array $edge, $i) {
            return ['id' => 'e' . $i, 'fromNodeId' => $edge[0], 'fromPort' => $edge[1], 'toNodeId' => $edge[2]];
        }, $edges, array_keys($edges));
        $this->workflows[$workflowId]['nodes'] = $nodes;
        $this->workflows[$workflowId]['edges'] = $edges;

        return $this->versions->publish($workflowId, $nodes, $edges);
    }

    /**
     * @return string
     */
    private function suffix(): string
    {
        return '-' . substr($this->project, -12);
    }

    /**
     * @param string $id
     * @param string $category
     * @param string $kind
     * @return array
     */
    private function node(string $id, string $category, string $kind): array
    {
        return ['id' => $id, 'name' => $id, 'category' => $category, 'kind' => $kind, 'config' => []];
    }

    /**
     * Append an event about a new issue of this test's project to the outbox.
     *
     * @param string $eventName
     * @param array  $origin
     * @param array  $resource More of the issue's fields in the payload
     * @return void
     */
    private function appendEvent(string $eventName, array $origin, array $resource = []): void
    {
        $resourceId = create_guid();
        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", "workspaceId", "projectId", "resourceType", "resourceId",'
            . ' payload, origin, traceparent, "createdAt", "dispatchedAt")'
            . ' VALUES (?, ?, ?, NULL, ?, \'Issue\', ?, ?, ?, NULL, ?, NULL)',
            [
                create_guid(),
                create_guid(),
                $eventName,
                $this->project,
                $resourceId,
                json_encode([
                    'projectId' => $this->project,
                    'resource' => ['type' => 'Issue', 'id' => $resourceId] + $resource,
                ]),
                json_encode($origin),
                gmdate('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * @param bool $askWaits     Whether ask_user steps wait without writing anything (a stub actor)
     * @param int  $loopMaxItems The most items a loop may run; a loop keeps at most 2 child runs in flight
     * @return Worker
     */
    private function worker(bool $askWaits = false, int $loopMaxItems = 1000): Worker
    {
        $config = new RuntimeConfig();
        $logger = new Logger('test', ['local' => new StreamAdapter('php://memory')]);
        $work = new PostgresJobQueue($this->db, $config);
        $calls = new SubProcessCall($this->graph(), $this->versions);
        $steps = new WorkflowStepJob(
            $this->db,
            $work,
            new WorkflowStep(
                $this->actions(),
                $askWaits ? $this->waitingActors() : null,
                null,
                null,
                $calls,
                new LoopOver($calls, new ExpressionResolver(), $loopMaxItems, 2)
            ),
            $this->graph(),
            null,
            new WorkflowChangeOutbox(),
            $this->versions
        );
        $timeouts = new ActorStepTimeouts(new ActorSteps(), new QueuedStepResumer($work));

        return new Worker(
            new PostgresJobQueue($this->control, $config),
            $work,
            $this->db,
            new JobNotifications($this->control),
            new JobHandlers([
                new WorkflowStepHandler($steps, new RunNotices()),
                new WorkflowResumeHandler(
                    new WorkflowResumeJob($this->db, $work, $this->graph(), null, $this->versions),
                    new RunNotices()
                ),
                new AgentStepClaimTimeoutHandler($timeouts),
                new AgentStepFinishTimeoutHandler($timeouts),
            ]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, new JobFailurePolicy($config)),
            $logger,
            'test-worker',
            new OutboxDispatcher($this->db, new EventRunStarter(
                $this->db,
                $work,
                $logger,
                $this->matcher(),
                $this->graph(),
                $this->versions
            ), $logger)
        );
    }

    /**
     * @return WorkflowGraphReader
     */
    private function graph(): WorkflowGraphReader
    {
        $workflows = &$this->workflows;

        return new class ($workflows) extends WorkflowGraphReader {
            private $workflows;

            public function __construct(array &$workflows)
            {
                $this->workflows = &$workflows;
            }

            public function workflow($workflowId)
            {
                return isset($this->workflows[$workflowId]) ? [
                    'id' => $workflowId, 'name' => $workflowId, 'status' => $this->workflows[$workflowId]['status'],
                    'version' => 1, 'ownerId' => null, 'createdUser' => '1',
                    'scope' => $this->workflows[$workflowId]['scope'] ?? [],
                    // As a workflow from before the cascade settings has them (Workflows D-003).
                    'allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0,
                ] : null;
            }

            public function nodes($workflowId)
            {
                return isset($this->workflows[$workflowId]) ? $this->workflows[$workflowId]['nodes'] : [];
            }

            public function edges($workflowId)
            {
                return isset($this->workflows[$workflowId]) ? $this->workflows[$workflowId]['edges'] : [];
            }
        };
    }

    /**
     * @return TriggerMatcher
     */
    private function matcher(): TriggerMatcher
    {
        $triggers = &$this->triggers;
        $project = $this->project;

        return new class ($triggers, $project, $this->versions) extends TriggerMatcher {
            private $triggers;
            private $project;
            private $versions;

            public function __construct(array &$triggers, $project, InMemoryWorkflowVersions $versions)
            {
                $this->triggers = &$triggers;
                $this->project = $project;
                $this->versions = $versions;
            }

            public function matches($eventName, $projectId)
            {
                if ($projectId !== $this->project || !isset($this->triggers[$eventName])) {
                    return [];
                }

                return array_map(function (array $trigger) {
                    $version = $this->versions->latest($trigger[0]);

                    return [
                        'workflowId' => $trigger[0], 'nodeId' => $trigger[1], 'config' => [], 'scope' => [],
                        'versionId' => $version['id'], 'versionNumber' => $version['number'],
                    ];
                }, $this->triggers[$eventName]);
            }
        };
    }

    /**
     * Actions whose `set_status` moves an issue of the run's project from New to Done, as a step's change. `notify`
     * fails not retryable, `create_wiki` needs attention, `create_issue` fails retryable, `add_comment` records
     * the `error` it reads in $errorsSeen, and `assign` records the `compensated` it reads in $compensatedSeen and
     * outputs its config's assigneeId as `assigned`.
     *
     * @return ActionCatalog
     */
    private function actions(): ActionCatalog
    {
        return new class extends ActionCatalog {
            public function __construct()
            {
            }

            public function action($kind)
            {
                if ($kind === 'assign') {
                    return new class extends WorkflowAction {
                        public function __construct()
                        {
                        }

                        public function run(array $config, RunContext $context)
                        {
                            DurableRunPathsTest::$compensatedSeen[] = $context->values()['compensated'] ?? null;
                            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
                            DurableRunPathsTest::$runsSeen[] = $db->fetchOne(
                                'SELECT status, error, "finishedAt" FROM workflow_runs WHERE id = ?',
                                Enum::FETCH_ASSOC,
                                [$context->runId]
                            );

                            return ['assigned' => $config['assigneeId'] ?? null];
                        }
                    };
                }
                if (in_array($kind, ['notify', 'create_wiki', 'create_issue', 'add_comment'], true)) {
                    return new class ($kind) extends WorkflowAction {
                        private $kind;

                        public function __construct(string $kind)
                        {
                            $this->kind = $kind;
                        }

                        public function run(array $config, RunContext $context)
                        {
                            switch ($this->kind) {
                                case 'notify':
                                    if (DurableRunPathsTest::$notifyFails) {
                                        throw DurableRunPathsTest::$notifyError ?: new WorkflowStepException('The branch failed.');
                                    }

                                    break;
                                case 'create_wiki':
                                    throw new NeedsAttentionJobError('The token was revoked.');
                                case 'create_issue':
                                    throw new \RuntimeException('The connection was reset.');
                            }
                            DurableRunPathsTest::$errorsSeen[] = $context->values()['error'] ?? null;

                            return [];
                        }
                    };
                }

                return new class extends WorkflowAction {
                    public function __construct()
                    {
                    }

                    public function run(array $config, RunContext $context)
                    {
                        $issue = new Issue();
                        $issue->id = create_guid();
                        $issue->projectId = $context->payload['projectId'];
                        $issue->status = 'Done';
                        $issue->audit = ['status' => ['old' => 'New', 'new' => 'Done']];
                        $context->changed($issue, 'update');

                        return [];
                    }
                };
            }
        };
    }

    /**
     * Actors that leave their step waiting and write nothing.
     *
     * @return ActorCatalog
     */
    private function waitingActors(): ActorCatalog
    {
        return new class extends ActorCatalog {
            public function __construct()
            {
            }

            public function actor($kind)
            {
                return new class extends WorkflowAction {
                    public function __construct()
                    {
                    }

                    public function run(array $config, RunContext $context)
                    {
                        return [];
                    }
                };
            }
        };
    }

    /**
     * @param array[] $recovered
     * @param string  $runId
     * @return array[] Only this test's run
     */
    private function recovered(array $recovered, string $runId): array
    {
        return array_values(array_filter($recovered, function (array $run) use ($runId) {
            return $run['id'] === $runId;
        }));
    }

    /**
     * @param string $workflowId
     * @return array[]
     */
    private function runsOf(string $workflowId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM workflow_runs WHERE "workflowId" = ? ORDER BY "dateCreated", depth',
            Enum::FETCH_ASSOC,
            [$workflowId . (isset($this->workflows[$workflowId]) ? '' : $this->suffix())]
        );
    }

    /**
     * @param string $runId
     * @return array
     */
    private function runRow(string $runId): array
    {
        return $this->db->fetchOne('SELECT * FROM workflow_runs WHERE id = ?', Enum::FETCH_ASSOC, [$runId]);
    }

    /**
     * @param string $runId
     * @return array[]
     */
    private function steps(string $runId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM workflow_run_steps WHERE "runId" = ? ORDER BY sequence',
            Enum::FETCH_ASSOC,
            [$runId]
        );
    }

    /**
     * @param string $runId
     * @return array[]
     */
    private function jobsOf(string $runId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM jobs WHERE "runId" = ? AND status IN (\'queued\', \'leased\')',
            Enum::FETCH_ASSOC,
            [$runId]
        );
    }
}
