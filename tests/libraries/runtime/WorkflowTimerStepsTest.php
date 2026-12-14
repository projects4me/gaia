<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Clock\OverdueExpectations;
use Gaia\Libraries\Runtime\Handlers\WorkflowResumeHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowStepHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowTimerHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\QueuedStepResumer;
use Gaia\Libraries\Workflows\RunCancellation;
use Gaia\Libraries\Workflows\RunJournal;
use Gaia\Libraries\Workflows\RunNotices;
use Gaia\Libraries\Workflows\StuckRunRecovery;
use Gaia\Libraries\Workflows\TimerStepFiring;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowResumeJob;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Gaia\Libraries\Workflows\WorkflowStep;
use Gaia\Libraries\Workflows\WorkflowStepJob;
use Gaia\Libraries\Workflows\WorkflowStepQueue;
use Gaia\Libraries\Workflows\WorkflowTimer;
use Gaia\Libraries\Workflows\WorkflowTimerJobs;
use Gaia\Tests\Libraries\Workflows\InMemoryWorkflowVersions;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the timer steps (Clock D-007) on the test database: a delay or wait_until step leaves its run
 * waiting with a workflow.timer job due at the step's time, queued in the step's transaction; the timer resumes the
 * run by `done` once due, a time already passed goes on at once, a cancel cancels the timer, and a timer run again
 * resumes nothing twice. Time passing is simulated by moving the timer job's dueAt. The graph reader is a stub that
 * answers only for this test's workflows; the test deletes its own rows afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTimerStepsTest extends TestCase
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
    private $suffix;

    /**
     * @var string[] The ids of this test's workflows
     */
    private $workflows = [];

    /**
     * @var InMemoryWorkflowVersions
     */
    private $versions;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->db = $di->getShared('db');
        $this->control = $di->get('db');
        $this->suffix = '-' . substr(md5(uniqid('', true)), 0, 12);
        $this->workflows = [];
        $this->versions = new InMemoryWorkflowVersions();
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
        foreach ($this->workflows as $workflowId) {
            $runs = 'SELECT id FROM workflow_runs WHERE "workflowId" = ?';
            $this->db->execute('DELETE FROM jobs WHERE "runId" IN (' . $runs . ')', [$workflowId]);
            $this->db->execute('DELETE FROM workflow_run_steps WHERE "runId" IN (' . $runs . ')', [$workflowId]);
            $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" = ?', [$workflowId]);
        }
        $this->control->close();
    }

    /**
     * A delay step journals the step waiting with its dueAt, sets the run waiting and queues an expected
     * workflow.timer job on the internal lane due then, keyed by the step. Once due, the timer resumes the run by
     * `done` and the run goes on to the end.
     *
     * @return void
     */
    public function testADelayWaitsForItsTimerAndResumesTheRunByDoneOnceDue()
    {
        $runId = $this->start($this->timerThenEnd('delay', ['duration' => 'PT15M']));

        $this->assertSame('waiting', $this->runRow($runId)['status']);
        $step = $this->steps($runId)[1];
        $this->assertSame(['delay', 'waiting', null], [$step['nodeId'], $step['status'], $step['port']]);
        $dueAt = json_decode($step['outputs'], true)['dueAt'];
        $this->assertEqualsWithDelta(time() + 900, strtotime($dueAt . ' UTC'), 30);
        $timer = $this->timer($step['id']);
        $this->assertSame(
            [WorkflowTimerJobs::KIND, 'internal', 'queued', WorkflowTimerJobs::key($step['id']), $runId, $dueAt],
            [$timer['kind'], $timer['lane'], $timer['status'], $timer['idempotencyKey'], $timer['runId'],
                substr($timer['dueAt'], 0, 19)]
        );
        $this->assertNotNull($timer['expectBy'], 'an expected timer the overdue view covers');

        $this->worker()->drain(['internal']);
        $this->assertSame('waiting', $this->runRow($runId)['status'], 'not due yet');

        $this->makeDue($timer['id']);
        $this->worker()->drain(['internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $steps = $this->steps($runId);
        $this->assertSame(['trigger', 'delay', 'done'], array_column($steps, 'nodeId'));
        $this->assertSame(['completed', 'done'], [$steps[1]['status'], $steps[1]['port']]);
        $outputs = json_decode($steps[1]['outputs'], true);
        $this->assertSame($dueAt, $outputs['dueAt']);
        $this->assertArrayHasKey('firedAt', $outputs);
        $this->assertSame('succeeded', $this->timer($step['id'])['status']);
    }

    /**
     * A timer not run by its dueAt plus the timer grace shows in runtime_overdue as a timer.fire.
     *
     * @return void
     */
    public function testALateTimerIsAnOverdueTimerFire()
    {
        $runId = $this->start($this->timerThenEnd('delay', ['duration' => 'PT15M']));
        $timer = $this->timer($this->steps($runId)[1]['id']);
        $this->db->execute(
            'UPDATE jobs SET "dueAt" = "dueAt" - INTERVAL \'2 hours\', "expectBy" = "expectBy" - INTERVAL \'2 hours\''
            . ' WHERE id = ?',
            [$timer['id']]
        );

        $overdue = $this->db->fetchColumn(
            'SELECT COUNT(*) FROM runtime_overdue WHERE kind = ? AND "subjectId" = ?',
            [OverdueExpectations::TIMER_FIRE, $timer['id']]
        );
        $this->assertSame(1, (int) $overdue);
    }

    /**
     * A wait_until step waits until the date its expression resolves to from the run's record.
     *
     * @return void
     */
    public function testAWaitUntilWaitsUntilTheRecordsDate()
    {
        $endDate = gmdate('Y-m-d H:i:s', time() + 2 * 86400);
        $runId = $this->start(
            $this->timerThenEnd('wait_until', ['until' => '{issue.endDate}']),
            ['issue' => ['endDate' => $endDate]]
        );

        $this->assertSame('waiting', $this->runRow($runId)['status']);
        $step = $this->steps($runId)[1];
        $this->assertSame($endDate, json_decode($step['outputs'], true)['dueAt']);
        $this->assertSame($endDate, substr($this->timer($step['id'])['dueAt'], 0, 19));
    }

    /**
     * A wait_until date already passed goes on by `done` at once: the run does not wait and no timer is queued.
     *
     * @return void
     */
    public function testAWaitUntilInThePastGoesOnAtOnce()
    {
        $runId = $this->start(
            $this->timerThenEnd('wait_until', ['until' => '{issue.endDate}']),
            ['issue' => ['endDate' => gmdate('Y-m-d H:i:s', time() - 3600)]]
        );

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $steps = $this->steps($runId);
        $this->assertSame(['trigger', 'delay', 'done'], array_column($steps, 'nodeId'));
        $this->assertSame(['completed', 'done'], [$steps[1]['status'], $steps[1]['port']]);
        $this->assertNull($this->timer($steps[1]['id']));
    }

    /**
     * A wait_until whose expression does not resolve to a date fails the step and the run, with a clear error.
     *
     * @return void
     */
    public function testAWaitUntilThatDoesNotResolveFailsTheStep()
    {
        $runId = $this->start($this->timerThenEnd('wait_until', ['until' => '{issue.missing}']), ['issue' => []]);

        $run = $this->runRow($runId);
        $this->assertSame('failed', $run['status']);
        $step = $this->steps($runId)[1];
        $this->assertSame('failed', $step['status']);
        $this->assertSame('config.until "{issue.missing}" did not resolve to a date and time (got null).', $step['error']);
        $this->assertSame($step['error'], $run['error']);
        $this->assertNull($this->timer($step['id']));
    }

    /**
     * A run waiting on a timer is not stuck; cancelling it cancels its timer and its waiting step.
     *
     * @return void
     */
    public function testCancellingARunWaitingOnATimerCancelsTheTimer()
    {
        $runId = $this->start($this->timerThenEnd('delay', ['duration' => 'P1D']));
        $stepId = $this->steps($runId)[1]['id'];

        $queue = new PostgresJobQueue($this->db, new RuntimeConfig());
        $later = new \DateTimeImmutable('+' . (StuckRunRecovery::QUIET_SECONDS + 60) . ' seconds');
        $recovered = (new StuckRunRecovery($this->db, $queue, $this->versions))->recover($later);
        $this->assertNotContains($runId, array_column($recovered, 'id'), 'a run waiting on a timer is not stuck');

        $this->assertTrue((new RunCancellation($this->db, $queue))->cancel($runId));

        $this->assertSame('cancelled', $this->runRow($runId)['status']);
        $this->assertSame('cancelled', $this->steps($runId)[1]['status']);
        $this->assertSame('cancelled', $this->timer($stepId)['status']);
    }

    /**
     * A timer that fires after its run was cancelled resumes nothing.
     *
     * @return void
     */
    public function testATimerFiringAfterCancelDoesNothing()
    {
        $runId = $this->start($this->timerThenEnd('delay', ['duration' => 'P1D']));
        $stepId = $this->steps($runId)[1]['id'];
        $this->assertTrue((new RunCancellation($this->db, new PostgresJobQueue($this->db, new RuntimeConfig())))->cancel($runId));

        $this->db->begin();
        $fired = (new TimerStepFiring(new RunJournal(), new QueuedStepResumer()))
            ->fire($stepId, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->db->commit();

        $this->assertFalse($fired);
        $resumes = $this->db->fetchColumn(
            'SELECT COUNT(*) FROM jobs WHERE "stepId" = ? AND kind = ?',
            [$stepId, WorkflowResumeJob::KIND]
        );
        $this->assertSame(0, (int) $resumes);
    }

    /**
     * A timer job without a step is refused without retries.
     *
     * @return void
     */
    public function testATimerJobWithoutAStepIsNotRetried()
    {
        $job = $this->createMock(Job::class);
        $job->method('payload')->willReturn([]);

        $this->expectException(NonRetryableJobError::class);
        (new WorkflowTimerHandler())->handle($job, $this->createMock(JobContext::class));
    }

    /**
     * A timer run again resumes nothing twice: two fires before the resume runs queue one resume, and a fire after
     * the run went on does nothing.
     *
     * @return void
     */
    public function testATimerRunAgainDoesNotResumeTheRunTwice()
    {
        $runId = $this->start($this->timerThenEnd('delay', ['duration' => 'PT15M']));
        $stepId = $this->steps($runId)[1]['id'];
        $firing = new TimerStepFiring(new RunJournal(), new QueuedStepResumer());
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->db->begin();
        $this->assertTrue($firing->fire($stepId, $now));
        $this->assertTrue($firing->fire($stepId, $now));
        $this->db->commit();
        $resumes = $this->db->fetchColumn(
            'SELECT COUNT(*) FROM jobs WHERE "stepId" = ? AND kind = ?',
            [$stepId, WorkflowResumeJob::KIND]
        );
        $this->assertSame(1, (int) $resumes);

        $this->makeDue($this->timer($stepId)['id']);
        $this->worker()->drain(['internal']);
        $this->assertSame('completed', $this->runRow($runId)['status']);

        $this->db->begin();
        $this->assertFalse($firing->fire($stepId, $now), 'the step no longer waits');
        $this->db->commit();
        $this->worker()->drain(['internal']);
        $this->assertSame(['trigger', 'delay', 'done'], array_column($this->steps($runId), 'nodeId'));
    }

    /**
     * Start a run of the workflow on its latest version, as the dispatcher does, and drain its steps.
     *
     * @param string $workflowId
     * @param array  $inputs     The run's payload besides the project
     * @return string The run's id
     */
    private function start(string $workflowId, array $inputs = []): string
    {
        $runId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $version = $this->versions->latest($workflowId);
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "workflowVersionId", "triggerNodeId",'
            . ' depth, status, inputs, "startedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, \'trigger\', 0, \'running\', ?, ?, ?, ?, false)',
            [$runId, $workflowId, $version['number'], $version['id'], json_encode($inputs), $now, $now, $now]
        );
        $this->db->begin();
        (new WorkflowStepQueue(new PostgresJobQueue($this->db, new RuntimeConfig())))
            ->queue('issue.status.changed', $runId, 'trigger', 1, 1);
        $this->db->commit();
        $this->worker()->drain(['internal']);

        return $runId;
    }

    /**
     * A workflow: trigger, a timer step `delay` of the kind, end on `done`.
     *
     * @param string $kind
     * @param array  $config
     * @return string The workflow's id
     */
    private function timerThenEnd(string $kind, array $config): string
    {
        $id = 'wf-timer' . $this->suffix . '-' . count($this->workflows);
        $this->workflows[] = $id;
        $node = function (string $nodeId, string $category, string $nodeKind, array $nodeConfig = []) {
            return ['id' => $nodeId, 'name' => $nodeId, 'category' => $category, 'kind' => $nodeKind, 'config' => $nodeConfig];
        };
        $this->versions->publish($id, [
            $node('trigger', 'trigger', 'issue.status.changed'),
            $node('delay', 'timer', $kind, $config),
            $node('done', 'action', 'end'),
        ], [
            ['id' => 'e0', 'fromNodeId' => 'trigger', 'fromPort' => 'next', 'toNodeId' => 'delay'],
            ['id' => 'e1', 'fromNodeId' => 'delay', 'fromPort' => 'done', 'toNodeId' => 'done'],
        ]);

        return $id;
    }

    /**
     * Let time pass for a timer: make its job due now.
     *
     * @param string $jobId
     * @return void
     */
    private function makeDue(string $jobId): void
    {
        $this->db->execute(
            'UPDATE jobs SET "dueAt" = (now() AT TIME ZONE \'UTC\') - INTERVAL \'1 second\' WHERE id = ?',
            [$jobId]
        );
    }

    /**
     * @param string $stepId
     * @return array|null The step's newest timer job
     */
    private function timer(string $stepId)
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM jobs WHERE "stepId" = ? AND kind = ? ORDER BY "createdAt" DESC LIMIT 1',
            Enum::FETCH_ASSOC,
            [$stepId, WorkflowTimerJobs::KIND]
        );

        return $row ?: null;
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
     * @return Worker
     */
    private function worker(): Worker
    {
        $config = new RuntimeConfig();
        $logger = new Logger('test', ['local' => new StreamAdapter('php://memory')]);
        $work = new PostgresJobQueue($this->db, $config);
        $steps = new WorkflowStepJob(
            $this->db,
            $work,
            new WorkflowStep(null, null, null, new WorkflowTimer(new ExpressionResolver(), 365)),
            $this->graph(),
            null,
            null,
            $this->versions
        );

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
                new WorkflowTimerHandler(new TimerStepFiring(new RunJournal(), new QueuedStepResumer($work))),
            ]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, new JobFailurePolicy($config)),
            $logger,
            'test-worker'
        );
    }

    /**
     * @return WorkflowGraphReader The workflow rows of this test's workflows, all active
     */
    private function graph(): WorkflowGraphReader
    {
        return new class ($this->workflows) extends WorkflowGraphReader {
            private $workflows;

            public function __construct(array $workflows)
            {
                $this->workflows = $workflows;
            }

            public function workflow($workflowId)
            {
                return in_array($workflowId, $this->workflows, true) ? [
                    'id' => $workflowId, 'name' => $workflowId, 'status' => WorkflowStatus::ACTIVE,
                    'version' => 1, 'ownerId' => null, 'createdUser' => '1', 'scope' => [],
                ] : null;
            }
        };
    }
}
