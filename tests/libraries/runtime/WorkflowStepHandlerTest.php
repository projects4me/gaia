<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\Handlers\WorkflowStepHandler;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\OutboxDispatcher;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\RunCancellation;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\RunJournal;
use Gaia\Libraries\Workflows\RunNotices;
use Gaia\Libraries\Workflows\TriggerMatcher;
use Gaia\Libraries\Workflows\WorkflowAction;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowRunEvents;
use Gaia\Libraries\Workflows\WorkflowRunner;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Gaia\Libraries\Workflows\WorkflowStep;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Gaia\Libraries\Workflows\WorkflowStepJob;
use Gaia\Libraries\Workflows\WorkflowVersionGraph;
use Gaia\Libraries\Workflows\CascadeLimits;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for durable workflow steps (PP-003, Runtime D-007) on the test database: an outbox row is
 * dispatched to a run and `worker drain` takes the run's steps as workflow.step jobs, one step per job, each step's
 * change, journal row and next job committing with the job. The graph reader, the trigger matcher and the actions are
 * stubs that answer only for this test's workflow; the actions write rows to a scratch table, so what a rollback undid
 * can be counted. The test deletes its own rows afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStepHandlerTest extends TestCase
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
     * @var string
     */
    private $workflowId;

    /**
     * @var array[] The graph's nodes
     */
    private $nodes = [];

    /**
     * @var array[] The graph's edges
     */
    private $edges = [];

    /**
     * @var array[] What workflow.run.finished was told
     */
    private $finished = [];

    /**
     * @var string|null The step kind whose journal write fails, after its action
     */
    private $journalFailsAfter;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->db = $di->getShared('db');
        $this->control = $di->get('db');
        $suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->project = 'wst-project-' . $suffix;
        $this->workflowId = 'wst-wf-' . $suffix;
        $this->finished = [];
        $this->journalFailsAfter = null;
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS workflow_step_test_writes ("runId" varchar(36), kind varchar(20), value varchar(50))'
        );
        $this->twoSteps();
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
        $runs = 'SELECT id FROM workflow_runs WHERE "workflowId" = ?';
        $this->db->execute('DELETE FROM jobs WHERE "runId" IN (' . $runs . ')', [$this->workflowId]);
        $this->db->execute('DELETE FROM workflow_run_steps WHERE "runId" IN (' . $runs . ')', [$this->workflowId]);
        $this->db->execute('DELETE FROM workflow_step_test_writes WHERE "runId" IN (' . $runs . ')', [$this->workflowId]);
        $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" = ?', [$this->workflowId]);
        $this->db->execute('DELETE FROM outbox WHERE "projectId" = ?', [$this->project]);
        $this->control->close();
    }

    /**
     * Acceptance: a run the dispatcher created completes through step jobs (trigger, set_field, add_comment), one job
     * per step, with the same journal rows as the inline runner, and workflow.run.finished is published once.
     *
     * @return void
     */
    public function testADispatchedRunCompletesThroughStepJobsWithTheInlineJournal()
    {
        $runId = $this->dispatchAndDrain();

        $run = $this->runRow($runId);
        $this->assertSame('completed', $run['status']);
        $this->assertNotNull($run['finishedAt']);
        $this->assertSame(['set_field:Ready', 'add_comment:Done'], $this->writes($runId));
        $this->assertSame([1, 2, 3], array_map('intval', array_column($this->jobs($runId), 'sequence')));
        $this->assertSame(['succeeded'], array_values(array_unique(array_column($this->jobs($runId), 'status'))));

        $inline = $this->inlineRun();
        $this->assertSame($this->comparable($inline), $this->comparable($runId));

        $this->assertCount(1, $this->finished);
        $this->assertSame([
            'runId' => $runId,
            'workflowId' => $this->workflowId,
            'projectId' => $this->project,
            'status' => 'completed',
            'test' => false,
        ], array_intersect_key($this->finished[0], array_flip(['runId', 'workflowId', 'projectId', 'status', 'test'])));
    }

    /**
     * A transform step (Workflows D-019) stores its values on the run and on its step; the next step, taken by its own
     * job, reads them as `vars`. The inline runner journals the same.
     *
     * @return void
     */
    public function testATransformStepsVarsAreReadByTheNextStepsJob()
    {
        $this->nodes[1] = ['id' => 'name', 'name' => 'name', 'category' => 'action', 'kind' => 'transform', 'config' => [
            'outputs' => ['releaseName' => ['expr' => ['concat' => ['Release ', ['field' => 'resource.type']]]]],
        ]];
        $this->nodes[] = ['id' => 'set', 'name' => 'set', 'category' => 'action', 'kind' => 'set_field',
            'config' => ['field' => 'priority', 'value' => '{vars.releaseName}']];
        $this->edges[1] = ['id' => 'e2', 'fromNodeId' => 'name', 'fromPort' => 'next', 'toNodeId' => 'set'];
        $this->edges[0]['toNodeId'] = 'name';
        $this->edges[] = ['id' => 'e3', 'fromNodeId' => 'set', 'fromPort' => 'next', 'toNodeId' => 'comment'];

        $runId = $this->dispatchAndDrain();

        $run = $this->runRow($runId);
        $this->assertSame('completed', $run['status']);
        $this->assertSame(['releaseName' => 'Release Issue'], json_decode($run['vars'], true));
        $steps = $this->steps($runId);
        $this->assertSame(['trigger', 'name', 'set', 'comment'], array_column($steps, 'nodeId'));
        $this->assertSame('next', $steps[1]['port']);
        $this->assertSame(['releaseName' => 'Release Issue'], json_decode($steps[1]['outputs'], true));
        $this->assertSame(['field' => 'priority', 'value' => 'Release Issue'], json_decode($steps[2]['inputs'], true));
        $this->assertSame([1, 2, 3, 4], array_map('intval', array_column($this->jobs($runId), 'sequence')));

        $inline = $this->inlineRun();
        $this->assertSame($this->comparable($inline), $this->comparable($runId));
        $this->assertSame(['releaseName' => 'Release Issue'], json_decode($this->runRow($inline)['vars'], true));
    }

    /**
     * A transform whose expression fails fails its step non_retryable with the expression's path, and the run with it;
     * no vars are stored.
     *
     * @return void
     */
    public function testAFailingTransformFailsTheRun()
    {
        $this->nodes[1] = ['id' => 'set', 'name' => 'set', 'category' => 'action', 'kind' => 'transform', 'config' => [
            'outputs' => ['n' => ['expr' => ['nope' => [1]]]],
        ]];

        $runId = $this->dispatchAndDrain();

        $run = $this->runRow($runId);
        $this->assertSame('failed', $run['status']);
        $this->assertStringStartsWith('outputs.n.expr.nope: unknown_function:', $run['error']);
        $this->assertNull($run['vars']);
        $failed = $this->steps($runId)[1];
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('non_retryable', json_decode($failed['outputs'], true)['class']);
        $this->assertSame([], $this->writes($runId));
    }

    /**
     * A failure after the step's action (here its journal write) rolls the action's change and the journal back
     * together: the job is retried, and the run is still running with no step at that sequence. The retry, with the
     * journal back, applies the change once and completes the run.
     *
     * @return void
     */
    public function testAFailureAfterTheActionRollsBackTheChangeAndTheJournal()
    {
        $this->journalFailsAfter = 'set_field';

        $runId = $this->dispatchAndDrain();

        $this->assertSame('running', $this->runRow($runId)['status']);
        $this->assertSame([], $this->writes($runId), 'the set_field change was rolled back');
        $this->assertSame([1], array_map('intval', array_column($this->steps($runId), 'sequence')));
        $job = $this->jobAt($runId, 2);
        $this->assertContains($job['status'], ['queued', 'dead'], 'the step job failed and is retried');
        $this->assertGreaterThanOrEqual(1, (int) $job['attempts']);
        $this->assertStringContainsString('journal down', (string) $job['lastError']);
        $this->assertSame([], $this->finished);

        // Once the journal is back, the retried job carries the step out once and the run completes.
        $this->journalFailsAfter = null;
        $this->db->execute(
            'UPDATE jobs SET status = ?, "dueAt" = now() - interval \'1 second\', attempts = 0 WHERE id = ?',
            ['queued', $job['id']]
        );
        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame(['set_field:Ready', 'add_comment:Done'], $this->writes($runId));
        $this->assertSame([1, 2, 3], array_map('intval', array_column($this->steps($runId), 'sequence')));
        $this->assertCount(1, $this->finished);
    }

    /**
     * A step that fails is journaled as failed and fails the run; the change its action made before failing is
     * rolled back, and workflow.run.finished says failed.
     *
     * @return void
     */
    public function testAFailingStepFailsTheRunAndUndoesItsChange()
    {
        $this->nodes[1]['config']['fail'] = true;

        $runId = $this->dispatchAndDrain();

        $run = $this->runRow($runId);
        $this->assertSame('failed', $run['status']);
        $this->assertSame('Ready cannot be set', $run['error']);
        $this->assertSame([], $this->writes($runId));
        $steps = $this->steps($runId);
        $this->assertSame(['completed', 'failed'], array_column($steps, 'status'));
        $this->assertSame('Ready cannot be set', $steps[1]['error']);
        $this->assertSame('succeeded', $this->jobAt($runId, 2)['status']);
        $this->assertCount(1, $this->finished);
        $this->assertSame('failed', $this->finished[0]['status']);
    }

    /**
     * A step job run again finds its step in the journal and goes on from it: set_field is not applied twice.
     *
     * @return void
     */
    public function testAStepJobRunAgainDoesNotRepeatItsAction()
    {
        $runId = $this->dispatchAndDrain();
        // Put the run back to just after its set_field step committed, then run that step's job once more.
        $this->db->execute('DELETE FROM workflow_run_steps WHERE "runId" = ? AND sequence = 3', [$runId]);
        $this->db->execute('DELETE FROM workflow_step_test_writes WHERE "runId" = ? AND kind = ?', [$runId, 'add_comment']);
        $this->db->execute('UPDATE workflow_runs SET status = ?, "finishedAt" = NULL WHERE id = ?', ['running', $runId]);
        $this->reactivateTokens($runId);
        $this->enqueue(['runId' => $runId, 'nodeId' => 'set', 'sequence' => 2]);
        $this->finished = [];

        $this->worker()->drain(['internal']);

        $this->assertSame(['set_field:Ready', 'add_comment:Done'], $this->writes($runId));
        $this->assertSame([1, 2, 3], array_map('intval', array_column($this->steps($runId), 'sequence')));
        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertCount(1, $this->finished);
    }

    /**
     * The walk's step limit holds across jobs: the job past CascadeLimits::maxRunSteps() fails the run
     * without taking its step, even when its walk started late (a resumed run counts from the run's first step).
     *
     * @return void
     */
    public function testARunPastTheStepLimitFails()
    {
        $runId = $this->dispatchAndDrain();
        $this->db->execute('UPDATE workflow_runs SET status = ?, "finishedAt" = NULL WHERE id = ?', ['running', $runId]);
        $this->reactivateTokens($runId);
        $sequence = 1 + CascadeLimits::maxRunSteps();
        $this->enqueue(['runId' => $runId, 'nodeId' => 'set', 'sequence' => $sequence, 'first' => 480]);

        $this->worker()->drain(['internal']);

        $run = $this->runRow($runId);
        $this->assertSame('failed', $run['status']);
        $this->assertSame('The run took more than ' . CascadeLimits::maxRunSteps() . ' steps.', $run['error']);
        $this->assertNull($this->stepAt($runId, $sequence));
        $this->assertSame(['set_field:Ready', 'add_comment:Done'], $this->writes($runId));
    }

    /**
     * Puts the run's ended token back to active, as it stood before the run finished: a run that had tokens is not
     * adopted again.
     *
     * @param  string $runId
     * @return void
     */
    private function reactivateTokens(string $runId): void
    {
        $this->db->execute(
            'UPDATE run_tokens SET status = ? WHERE "runId" = ? AND deleted = false',
            ['active', $runId]
        );
    }

    /**
     * A job for a run that is no longer running does nothing and tells nobody.
     *
     * @return void
     */
    public function testAJobForAnEndedRunDoesNothing()
    {
        $runId = $this->dispatchAndDrain();
        $this->finished = [];
        $this->enqueue(['runId' => $runId, 'nodeId' => 'set', 'sequence' => 4]);

        $this->worker()->drain(['internal']);

        $this->assertSame(['set_field:Ready', 'add_comment:Done'], $this->writes($runId));
        $this->assertCount(3, $this->steps($runId));
        $this->assertSame('succeeded', $this->jobAt($runId, 4)['status']);
        $this->assertSame([], $this->finished);
    }

    /**
     * Cancelling a running run (Runtime D-008) cancels its queued step job, so the run takes no more steps; a run that
     * is no longer running or waiting is not cancelled.
     *
     * @return void
     */
    public function testACancelledRunTakesNoMoreSteps()
    {
        $runId = $this->dispatchAndDrain(['dispatcher']);
        $this->assertSame('queued', $this->jobAt($runId, 1)['status']);

        $this->assertTrue($this->cancellation()->cancel($runId));
        $this->worker()->drain(['internal']);

        $this->assertSame('cancelled', $this->runStatus($runId));
        $this->assertSame('cancelled', $this->jobAt($runId, 1)['status']);
        $this->assertSame([], $this->writes($runId));
        $this->assertSame([], $this->steps($runId));
        $this->assertFalse($this->cancellation()->cancel($runId), 'a cancelled run is not cancelled again');
        $this->assertSame([], $this->finished);
    }

    /**
     * A step job flagged because its run was cancelled while a worker held it stops at its safe point: it takes no
     * step and ends.
     *
     * @return void
     */
    public function testAFlaggedStepJobTakesNoStep()
    {
        $runId = $this->dispatchAndDrain(['dispatcher']);
        $this->db->execute(
            'UPDATE jobs SET "cancelRequestedAt" = (now() AT TIME ZONE \'UTC\') WHERE "runId" = ?',
            [$runId]
        );

        $this->worker()->drain(['internal']);

        $this->assertSame('succeeded', $this->jobAt($runId, 1)['status']);
        $this->assertSame([], $this->steps($runId));
        $this->assertSame([], $this->writes($runId));
    }

    /**
     * Cancelling a run that waits for an actor cancels its waiting step, so an answer can no longer carry it on.
     *
     * @return void
     */
    public function testCancellingAWaitingRunCancelsItsWaitingStep()
    {
        $runId = $this->dispatchAndDrain(['dispatcher']);
        $now = RunJournal::now();
        $this->db->execute('UPDATE workflow_runs SET status = \'waiting\' WHERE id = ?', [$runId]);
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status, inputs, outputs,'
            . ' "startedAt", deleted, "dateCreated", "dateModified")'
            . ' VALUES (?, ?, 1, \'set\', \'actor\', \'run_agent\', \'waiting\', \'{}\', \'{}\', ?, false, ?, ?)',
            [create_guid(), $runId, $now, $now, $now]
        );

        $this->assertTrue($this->cancellation()->cancel($runId));

        $step = $this->steps($runId)[0];
        $this->assertSame('cancelled', $step['status']);
        $this->assertNotNull($step['finishedAt']);
        $this->assertSame('cancelled', $this->runStatus($runId));
        $this->assertSame('cancelled', $this->jobAt($runId, 1)['status']);
        $this->assertFalse((new RunJournal())->answer($step['id'], 'next', []), 'the step no longer waits');
        $this->assertSame('cancelled', $this->runStatus($runId));
    }

    /**
     * @return RunCancellation
     */
    private function cancellation(): RunCancellation
    {
        return new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig()));
    }

    /**
     * @param string $runId
     * @return string
     */
    private function runStatus(string $runId): string
    {
        return (string) $this->db->fetchColumn('SELECT status FROM workflow_runs WHERE id = ?', [$runId]);
    }

    /**
     * The graph: a trigger, set_field and add_comment.
     *
     * @return void
     */
    private function twoSteps(): void
    {
        $this->nodes = [
            ['id' => 'trigger', 'name' => 'trigger', 'category' => 'trigger', 'kind' => 'issue.status.changed', 'config' => []],
            ['id' => 'set', 'name' => 'set', 'category' => 'action', 'kind' => 'set_field',
                'config' => ['field' => 'priority', 'value' => 'Ready']],
            ['id' => 'comment', 'name' => 'comment', 'category' => 'action', 'kind' => 'add_comment',
                'config' => ['body' => 'Done']],
        ];
        $this->edges = [
            ['id' => 'e1', 'fromNodeId' => 'trigger', 'fromPort' => 'next', 'toNodeId' => 'set'],
            ['id' => 'e2', 'fromNodeId' => 'set', 'fromPort' => 'next', 'toNodeId' => 'comment'],
        ];
    }

    /**
     * Append an issue.status.changed row for this test's project and drain the lanes (dispatcher and internal).
     *
     * @param string[] $lanes
     * @return string The run's id
     */
    private function dispatchAndDrain(array $lanes = ['dispatcher', 'internal']): string
    {
        $eventId = create_guid();
        $resourceId = create_guid();
        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", "workspaceId", "projectId", "resourceType", "resourceId",'
            . ' payload, origin, traceparent, "createdAt", "dispatchedAt")'
            . ' VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, NULL, ?, NULL)',
            [
                create_guid(),
                $eventId,
                'issue.status.changed',
                $this->project,
                'Issue',
                $resourceId,
                json_encode(['projectId' => $this->project, 'resource' => ['type' => 'Issue', 'id' => $resourceId]]),
                json_encode(['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]),
                gmdate('Y-m-d H:i:s'),
            ]
        );

        $this->worker()->drain($lanes);

        $runId = $this->db->fetchColumn(
            'SELECT id FROM workflow_runs WHERE "workflowId" = ? AND "eventId" = ?',
            [$this->workflowId, $eventId]
        );
        $this->assertNotFalse($runId, 'the dispatcher started the run');

        return (string) $runId;
    }

    /**
     * Run the same workflow with the inline runner.
     *
     * @return string The run's id
     */
    private function inlineRun(): string
    {
        $runner = new WorkflowRunner(
            null,
            $this->graph(),
            new RunJournal(),
            $this->actions(),
            null,
            null,
            null,
            null,
            $this->versions()
        );
        $runner->start($this->workflowId, 'trigger', [
            'eventName' => 'issue.status.changed',
            'eventId' => create_guid(),
            'projectId' => $this->project,
            'resource' => ['type' => 'Issue', 'id' => create_guid()],
        ]);

        return (string) $this->db->fetchColumn(
            'SELECT id FROM workflow_runs WHERE "workflowId" = ? AND "eventId" IS NOT NULL'
            . ' AND id NOT IN (SELECT "runId" FROM jobs WHERE "runId" IS NOT NULL)',
            [$this->workflowId]
        );
    }

    /**
     * The run's steps without their ids and times.
     *
     * @param string $runId
     * @return array[]
     */
    private function comparable(string $runId): array
    {
        return array_map(function (array $step) {
            return array_intersect_key(
                $step,
                array_flip(['sequence', 'nodeId', 'category', 'kind', 'status', 'port', 'inputs', 'outputs', 'error'])
            );
        }, $this->steps($runId));
    }

    /**
     * @return Worker
     */
    private function worker(): Worker
    {
        $config = new RuntimeConfig();
        $logger = new Logger('test', ['local' => new StreamAdapter('php://memory')]);
        $work = new PostgresJobQueue($this->db, $config);
        $journal = $this->journal();
        $steps = new WorkflowStepJob(
            $this->db,
            $work,
            new WorkflowStep($this->actions()),
            $this->graph(),
            $journal,
            null,
            $this->versions()
        );

        return new Worker(
            new PostgresJobQueue($this->control, $config),
            $work,
            $this->db,
            new JobNotifications($this->control),
            new JobHandlers([new WorkflowStepHandler($steps, new RunNotices(null, $this->runEvents()))]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, new JobFailurePolicy($config)),
            $logger,
            'test-worker',
            new OutboxDispatcher($this->db, new EventRunStarter($this->db, $work, $logger, $this->matcher(), $this->graph()), $logger)
        );
    }

    /**
     * Queue a workflow.step job on the internal lane.
     *
     * @param array $payload
     * @return void
     */
    private function enqueue(array $payload): void
    {
        $this->db->begin();
        (new PostgresJobQueue($this->db, new RuntimeConfig()))->enqueue(
            new NewJob('internal', WorkflowStepJob::KIND, $payload, ['runId' => $payload['runId']])
        );
        $this->db->commit();
    }

    /**
     * @return WorkflowGraphReader
     */
    private function graph(): WorkflowGraphReader
    {
        $test = $this;

        return new class ($test) extends WorkflowGraphReader {
            private $test;

            public function __construct($test)
            {
                $this->test = $test;
            }

            public function workflow($workflowId)
            {
                return $workflowId === $this->test->workflowId() ? [
                    'id' => $workflowId, 'name' => 'Step test', 'status' => WorkflowStatus::ACTIVE, 'version' => 3,
                    'ownerId' => null, 'createdUser' => '1', 'scope' => [],
                ] : null;
            }

            public function nodes($workflowId)
            {
                return $workflowId === $this->test->workflowId() ? $this->test->graphNodes() : [];
            }

            public function edges($workflowId)
            {
                return $workflowId === $this->test->workflowId() ? $this->test->graphEdges() : [];
            }
        };
    }

    /**
     * The workflow's published version 3, which holds the test's graph.
     *
     * @return WorkflowVersionGraph
     */
    private function versions(): WorkflowVersionGraph
    {
        $test = $this;

        return new class ($test) extends WorkflowVersionGraph {
            private $test;

            public function __construct($test)
            {
                $this->test = $test;
            }

            public function latest($workflowId)
            {
                return $workflowId === $this->test->workflowId()
                    ? ['id' => $this->test->versionId(), 'number' => 3]
                    : null;
            }

            public function nodes($versionId)
            {
                return $versionId === $this->test->versionId() ? $this->test->graphNodes() : [];
            }

            public function edges($versionId)
            {
                return $versionId === $this->test->versionId() ? $this->test->graphEdges() : [];
            }
        };
    }

    /**
     * @return string The id of the workflow's published version
     */
    public function versionId(): string
    {
        return $this->workflowId . '-v3';
    }

    /**
     * @return string
     */
    public function workflowId(): string
    {
        return $this->workflowId;
    }

    /**
     * @return array[]
     */
    public function graphNodes(): array
    {
        return $this->nodes;
    }

    /**
     * @return array[]
     */
    public function graphEdges(): array
    {
        return $this->edges;
    }

    /**
     * @return TriggerMatcher
     */
    private function matcher(): TriggerMatcher
    {
        $project = $this->project;
        $workflowId = $this->workflowId;

        return new class ($project, $workflowId) extends TriggerMatcher {
            private $project;
            private $workflowId;

            public function __construct($project, $workflowId)
            {
                $this->project = $project;
                $this->workflowId = $workflowId;
            }

            public function matches($eventName, $projectId)
            {
                if ($eventName !== 'issue.status.changed' || $projectId !== $this->project) {
                    return [];
                }

                return [[
                    'workflowId' => $this->workflowId, 'nodeId' => 'trigger', 'config' => [], 'scope' => [],
                    'versionId' => $this->workflowId . '-v3', 'versionNumber' => 3,
                ]];
            }
        };
    }

    /**
     * Actions that write a row to the scratch table on the shared connection: `<kind>:<value or body>`. With `fail`
     * set, the action writes and then fails.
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
                return new class ($kind) extends WorkflowAction {
                    private $kind;

                    public function __construct($kind)
                    {
                        $this->kind = $kind;
                    }

                    public function run(array $config, RunContext $context)
                    {
                        $value = isset($config['value']) ? $config['value'] : $config['body'];
                        \Phalcon\Di\Di::getDefault()->getShared('db')->execute(
                            'INSERT INTO workflow_step_test_writes ("runId", kind, value) VALUES (?, ?, ?)',
                            [$context->runId, $this->kind, $value]
                        );
                        if (!empty($config['fail'])) {
                            throw new WorkflowStepException("{$value} cannot be set");
                        }

                        return ['written' => $value];
                    }
                };
            }
        };
    }

    /**
     * The real journal, whose step write fails after the action for the kind journalFailsAfter names.
     *
     * @return RunJournal
     */
    private function journal(): RunJournal
    {
        $failsAfter = $this->journalFailsAfter;

        return new class ($failsAfter) extends RunJournal {
            private $failsAfter;

            public function __construct($failsAfter)
            {
                $this->failsAfter = $failsAfter;
            }

            public function step($runId, array $step)
            {
                parent::step($runId, $step);
                if ($step['kind'] === $this->failsAfter) {
                    throw new \RuntimeException('journal down');
                }
            }
        };
    }

    /**
     * @return WorkflowRunEvents
     */
    private function runEvents(): WorkflowRunEvents
    {
        return new class ($this->finished) implements WorkflowRunEvents {
            private $finished;

            public function __construct(array &$finished)
            {
                $this->finished = &$finished;
            }

            public function finished(array $run)
            {
                $this->finished[] = $run;
            }
        };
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
     * @param int $sequence
     * @return array|null
     */
    private function stepAt(string $runId, int $sequence): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM workflow_run_steps WHERE "runId" = ? AND sequence = ?',
            Enum::FETCH_ASSOC,
            [$runId, $sequence]
        );

        return $row ?: null;
    }

    /**
     * The run's jobs with their payload's sequence, oldest first.
     *
     * @param string $runId
     * @return array[]
     */
    private function jobs(string $runId): array
    {
        $jobs = $this->db->fetchAll(
            'SELECT * FROM jobs WHERE "runId" = ? ORDER BY "createdAt", id',
            Enum::FETCH_ASSOC,
            [$runId]
        );
        foreach ($jobs as &$job) {
            $job['sequence'] = (int) (json_decode((string) $job['payload'], true)['sequence'] ?? 0);
        }
        usort($jobs, function ($a, $b) {
            return $a['sequence'] <=> $b['sequence'];
        });

        return $jobs;
    }

    /**
     * @param string $runId
     * @param int $sequence
     * @return array
     */
    private function jobAt(string $runId, int $sequence): array
    {
        foreach ($this->jobs($runId) as $job) {
            if ($job['sequence'] === $sequence) {
                return $job;
            }
        }
        $this->fail("No job for step {$sequence} of run {$runId}.");
    }

    /**
     * @param string $runId
     * @return string[] `<kind>:<value>`
     */
    private function writes(string $runId): array
    {
        return array_map(function (array $row) {
            return $row['kind'] . ':' . $row['value'];
        }, $this->db->fetchAll(
            'SELECT kind, value FROM workflow_step_test_writes WHERE "runId" = ? ORDER BY kind DESC',
            Enum::FETCH_ASSOC,
            [$runId]
        ));
    }
}
