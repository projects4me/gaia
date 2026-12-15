<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\Handlers\WorkflowDryRunCleanupHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowDryRunHandler;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Workflows\DryRunRefusal;
use Gaia\Libraries\Workflows\WorkflowDryRun;
use Gaia\Libraries\Workflows\WorkflowDryRunCleanup;
use Gaia\Libraries\Workflows\WorkflowDryRunJob;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the `workflow.dryrun` job and the cleanup of old dry runs (Workflows D-014).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunJobTest extends TestCase
{
    /**
     * @var array[] The statements the fake connection ran: [sql, bind]
     */
    private $executed = [];

    public function testTheJobIsQueuedOnTheInternalLaneAtHighPriorityOncePerDryRun()
    {
        $queued = [];
        $jobs = $this->createMock(JobQueue::class);
        $jobs->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });

        (new WorkflowDryRunJob($this->db(null), $jobs))->queue('dry-1');

        $this->assertCount(1, $queued);
        $this->assertSame('internal', $queued[0]->lane());
        $this->assertSame('workflow.dryrun', $queued[0]->kind());
        $this->assertLessThan(NewJob::DEFAULT_PRIORITY, $queued[0]->priority());
        $this->assertSame('workflow.dryrun:dry-1', $queued[0]->idempotencyKey());
        $this->assertSame(['dryRunId' => 'dry-1'], json_decode($queued[0]->payload(), true));
    }

    public function testARunStoresTheTraceAsDone()
    {
        $executor = $this->createMock(WorkflowDryRun::class);
        $executor->expects($this->once())->method('run')
            ->with('wf-1', 'ver-1', ['projectId' => 'p1', 'triggerNodeId' => 't1'], 't1', ['n1' => 'done'])
            ->willReturn(['status' => 'completed', 'path' => ['t1']]);

        $ran = $this->job($this->row('ver-1'), $executor)->run(['dryRunId' => 'dry-1']);

        $this->assertTrue($ran);
        $this->assertSame('running', $this->executed[0][1][0]);
        $this->assertSame('done', $this->executed[1][1][0]);
        $this->assertSame(['status' => 'completed', 'path' => ['t1']], json_decode($this->executed[1][1][1], true));
    }

    public function testTheDraftIsRunWhenTheSourceIsDraft()
    {
        $executor = $this->createMock(WorkflowDryRun::class);
        $executor->expects($this->once())->method('run')
            ->with('wf-1', null, $this->anything(), 't1', $this->anything())
            ->willReturn([]);

        $this->job($this->row('draft'), $executor)->run(['dryRunId' => 'dry-1']);
    }

    public function testARefusalIsStoredAsFailedWithItsMessage()
    {
        $executor = $this->createMock(WorkflowDryRun::class);
        $executor->method('run')->willThrowException(new DryRunRefusal('The workflow has no trigger.', 422));

        $ran = $this->job($this->row('draft'), $executor)->run(['dryRunId' => 'dry-1']);

        $this->assertTrue($ran);
        $this->assertSame('failed', $this->executed[1][1][0]);
        $this->assertSame('The workflow has no trigger.', $this->executed[1][1][2]);
    }

    public function testAnUnexpectedErrorPropagatesAndStoresNothingAsFailed()
    {
        $executor = $this->createMock(WorkflowDryRun::class);
        $executor->method('run')->willThrowException(new \PDOException('SQLSTATE[XX000] internal'));

        try {
            $this->job($this->row('draft'), $executor)->run(['dryRunId' => 'dry-1']);
            $this->fail('The error should propagate.');
        } catch (\PDOException $e) {
            $this->assertCount(1, $this->executed);
            $this->assertSame('running', $this->executed[0][1][0]);
        }
    }

    public function testADryRunThatIsNoLongerQueuedIsLeftAlone()
    {
        $executor = $this->createMock(WorkflowDryRun::class);
        $executor->expects($this->never())->method('run');
        $row = $this->row('draft');
        $row['status'] = 'done';

        $this->assertFalse($this->job($row, $executor)->run(['dryRunId' => 'dry-1']));
        $this->assertSame([], $this->executed);
    }

    public function testAMissingDryRunIsLeftAlone()
    {
        $executor = $this->createMock(WorkflowDryRun::class);

        $this->assertFalse($this->job(null, $executor)->run(['dryRunId' => 'gone']));
    }

    public function testAPayloadWithoutAnIdIsNotRetried()
    {
        $this->expectException(NonRetryableJobError::class);

        $this->job(null, $this->createMock(WorkflowDryRun::class))->run([]);
    }

    public function testTheCleanupDeletesDryRunsOlderThanSevenDays()
    {
        $now = new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('UTC'));

        (new WorkflowDryRunCleanup($this->db(null)))->run($now);

        $this->assertStringContainsString('DELETE FROM workflow_dry_runs', $this->executed[0][0]);
        $this->assertSame(['2026-12-08 10:00:00'], $this->executed[0][1]);
    }

    public function testTheWorkerFindsTheHandlersByKind()
    {
        $handlers = JobHandlers::discover();

        $this->assertInstanceOf(WorkflowDryRunHandler::class, $handlers->forKind('workflow.dryrun'));
        $this->assertInstanceOf(WorkflowDryRunCleanupHandler::class, $handlers->forKind('workflowdryrun.cleanup'));
    }

    public function testTheCleanupIsASystemSchedule()
    {
        $schedules = require dirname(__DIR__, 3) . '/app/metadata/systemschedules.php';

        $this->assertSame('workflowdryrun.cleanup', $schedules['workflowdryrun.cleanup']['jobKind']);
        $this->assertSame(86400, $schedules['workflowdryrun.cleanup']['intervalSeconds']);
    }

    /**
     * @param  string $source
     * @return array
     */
    private function row($source)
    {
        return [
            'id' => 'dry-1',
            'workflowId' => 'wf-1',
            'source' => $source,
            'outcomes' => '{"n1":"done"}',
            'payload' => '{"projectId":"p1","triggerNodeId":"t1"}',
            'status' => 'queued',
        ];
    }

    /**
     * @param  array|null     $row
     * @param  WorkflowDryRun $executor
     * @return WorkflowDryRunJob
     */
    private function job($row, $executor)
    {
        return new WorkflowDryRunJob($this->db($row), $this->createMock(JobQueue::class), $executor);
    }

    /**
     * @param  array|null $row The dry run the lookup finds.
     * @return AdapterInterface
     */
    private function db($row)
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturn($row ?? []);
        $db->method('execute')->willReturnCallback(function ($sql, $bind = []) {
            $this->executed[] = [$sql, $bind];

            return true;
        });
        $db->method('affectedRows')->willReturn(0);

        return $db;
    }
}
