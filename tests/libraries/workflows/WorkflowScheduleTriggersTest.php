<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Runtime\OutboxWriter;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\ScheduleTriggerEvents;
use Gaia\Libraries\Workflows\WorkflowSchedules;
use Gaia\MVC\Models\Workflow;
use Gaia\MVC\REST\Controllers\Components\WorkflowSchedulesComponent;
use Phalcon\Db\Enum;
use Phalcon\Events\Event;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for workflow schedule triggers on the test database (Clock D-005): saving an Active workflow gives
 * each schedule trigger node a Schedule, a new version swaps them and disabling the workflow disables them; a slot
 * writes one outbox row per project of the scope, once, and the dispatcher starts the node's workflow only. Each test
 * runs in one transaction that is rolled back, so nothing it writes stays.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowScheduleTriggersTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string[]
     */
    private $projects;

    /**
     * @var string The user the test rows are created by
     */
    private $userId;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->projects = array_column($this->db->fetchAll(
            'SELECT id FROM projects WHERE deleted = 0 ORDER BY id LIMIT 2',
            Enum::FETCH_ASSOC
        ), 'id');
        $user = $this->db->fetchOne('SELECT id FROM users ORDER BY id LIMIT 1', Enum::FETCH_ASSOC);
        if (count($this->projects) < 2 || !$user) {
            $this->markTestSkipped('The test database needs two projects and a user.');
        }
        $this->userId = (string) $user['id'];
        $this->db->begin();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        while ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
    }

    /**
     * @return void
     */
    public function testActivatingAWorkflowCreatesItsSchedule()
    {
        $workflowId = $this->workflow('Active');
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *', 'timezone' => 'Europe/Berlin']);

        $this->saved($workflowId);

        $row = $this->schedule($workflowId, $nodeId);
        $this->assertSame('active', $row['status']);
        $this->assertSame('workflownode', $row['ownerType']);
        $this->assertSame($nodeId, $row['ownerId']);
        $this->assertSame('*/5 * * * *', $row['expression']);
        $this->assertSame('Europe/Berlin', $row['timezone']);
        $this->assertSame('workflow.schedule.start', $row['jobKind']);
        $this->assertSame(['workflowId' => $workflowId, 'nodeId' => $nodeId], json_decode($row['payload'], true));
        $this->assertNotNull($row['nextDueAt']);
        $this->assertCount(1, $this->liveFireJobs($row['id']));
    }

    /**
     * @return void
     */
    public function testANewVersionSwapsTheSchedulesAndDisablingStopsThem()
    {
        $workflowId = $this->workflow('Active');
        $old = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $this->saved($workflowId);

        $this->db->execute('UPDATE workflow_nodes SET deleted = true WHERE id = ?', [$old]);
        $new = $this->scheduleNode($workflowId, ['cron' => '0 * * * *']);
        $this->saved($workflowId);

        $this->assertSame('disabled', $this->schedule($workflowId, $old)['status']);
        $this->assertSame([], $this->liveFireJobs($this->schedule($workflowId, $old)['id']));
        $this->assertSame('active', $this->schedule($workflowId, $new)['status']);

        $this->db->execute('UPDATE workflows SET status = ? WHERE id = ?', ['Disabled', $workflowId]);
        $this->saved($workflowId);

        $this->assertSame('disabled', $this->schedule($workflowId, $new)['status']);
        $this->assertSame([], $this->liveFireJobs($this->schedule($workflowId, $new)['id']));
    }

    /**
     * Saving one workflow only touches its own schedules.
     *
     * @return void
     */
    public function testSavingAWorkflowLeavesOtherWorkflowsSchedulesAlone()
    {
        $first = $this->workflow('Active');
        $firstNode = $this->scheduleNode($first, ['cron' => '*/5 * * * *']);
        $second = $this->workflow('Active');
        $secondNode = $this->scheduleNode($second, ['cron' => '0 * * * *']);
        $this->saved($first);
        $this->saved($second);

        $this->db->execute('UPDATE workflows SET status = ? WHERE id = ?', ['Disabled', $first]);
        $this->saved($first);

        $this->assertSame('disabled', $this->schedule($first, $firstNode)['status']);
        $kept = $this->schedule($second, $secondNode);
        $this->assertSame('active', $kept['status']);
        $this->assertCount(1, $this->liveFireJobs($kept['id']));
    }

    /**
     * @return void
     */
    public function testASlotStartsOneRunPerScopeProjectOfItsWorkflowOnly()
    {
        $workflowId = $this->workflow('Active');
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $otherId = $this->workflow('Active');
        $this->scheduleNode($otherId, ['cron' => '*/5 * * * *']);
        $slot = new \DateTimeImmutable('2026-12-14 08:05:00', new \DateTimeZone('UTC'));

        $eventIds = $this->events()->raise($workflowId, $nodeId, $slot);
        $again = $this->events()->raise($workflowId, $nodeId, $slot);

        $this->assertCount(2, $eventIds);
        $this->assertSame($eventIds, $again, 'the same slot gives the same events');
        $rows = $this->outboxRows($eventIds);
        $this->assertCount(2, $rows, 'a repeated slot writes no second row');
        $this->assertEqualsCanonicalizing($this->projects, array_column($rows, 'projectId'));
        $payload = json_decode($rows[0]['payload'], true);
        $this->assertSame('schedule', $rows[0]['eventName']);
        $this->assertSame(['cron' => '*/5 * * * *', 'firedAt' => '2026-12-14T08:05:00Z'], $payload['schedule']);
        $this->assertSame(['Workflownode', $nodeId], [$rows[0]['resourceType'], $rows[0]['resourceId']]);
        $this->assertSame('schedule', json_decode($rows[0]['origin'], true)['type']);

        $starter = new EventRunStarter($this->db, new PostgresJobQueue($this->db, new RuntimeConfig()));
        foreach ($rows as $row) {
            $this->assertCount(1, $starter->start($row));
        }

        $this->assertSame(2, $this->runCount($workflowId), 'one run per project of the scope');
        $this->assertSame(0, $this->runCount($otherId), "another workflow's schedule trigger is not started");
    }

    /**
     * @return void
     */
    public function testASlotOfAWorkflowNoLongerActiveRaisesNothingAndDisablesItsSchedule()
    {
        $workflowId = $this->workflow('Active');
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $this->saved($workflowId);
        $this->db->execute('UPDATE workflows SET deleted = true WHERE id = ?', [$workflowId]);

        $slot = new \DateTimeImmutable('2026-12-14 08:05:00', new \DateTimeZone('UTC'));
        $this->assertSame([], $this->events()->raise($workflowId, $nodeId, $slot));
        $this->assertSame('disabled', $this->schedule($workflowId, $nodeId)['status']);
    }

    /**
     * Run what saving the workflow runs inside the save's transaction.
     *
     * @param  string $workflowId
     * @return void
     */
    private function saved(string $workflowId): void
    {
        $workflow = Workflow::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => $workflowId]]);
        (new WorkflowSchedulesComponent())->afterUpdateInTransaction(
            $this->createMock(Event::class),
            null,
            $workflow
        );
    }

    /**
     * @return ScheduleTriggerEvents
     */
    private function events(): ScheduleTriggerEvents
    {
        return new ScheduleTriggerEvents(
            new OutboxWriter($this->db, null, null, function () {
                return null;
            }),
            Schedules::onConnection($this->db, new RuntimeConfig())
        );
    }

    /**
     * @param  string $status
     * @return string
     */
    private function workflow(string $status): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO workflows (id, name, status, scope, version, deleted, "createdUser", "createdUserName",'
            . ' "modifiedUser", "modifiedUserName", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, ?, ?, 1, false, ?, \'Test\', ?, \'Test\', now(), now())',
            [$id, 'Schedule test ' . $id, $status, json_encode($this->projects), $this->userId, $this->userId]
        );

        return $id;
    }

    /**
     * @param  string $workflowId
     * @param  array  $config
     * @return string
     */
    private function scheduleNode(string $workflowId, array $config): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO workflow_nodes (id, "workflowId", category, kind, name, config, deleted, "createdUser",'
            . ' "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, ?, ?, ?, ?, false, ?, \'Test\', ?, \'Test\', now(), now())',
            [
                $id, $workflowId, 'trigger', 'schedule', 'Every five minutes', json_encode($config),
                $this->userId, $this->userId,
            ]
        );

        return $id;
    }

    /**
     * @param  string $workflowId
     * @param  string $nodeId
     * @return array
     */
    private function schedule(string $workflowId, string $nodeId): array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM schedules WHERE name = ?',
            Enum::FETCH_ASSOC,
            [WorkflowSchedules::name($workflowId, $nodeId)]
        );
        $this->assertIsArray($row, 'the node has a schedule');

        return $row;
    }

    /**
     * @param  string $scheduleId
     * @return array[]
     */
    private function liveFireJobs(string $scheduleId): array
    {
        return $this->db->fetchAll(
            'SELECT id FROM jobs WHERE kind = ? AND "idempotencyKey" LIKE ? AND status IN (\'queued\', \'leased\')',
            Enum::FETCH_ASSOC,
            ['schedule.fire', 'schedule:' . $scheduleId . ':%']
        );
    }

    /**
     * @param  string[] $eventIds
     * @return array[]
     */
    private function outboxRows(array $eventIds): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM outbox WHERE "eventId" IN (?, ?) ORDER BY "projectId"',
            Enum::FETCH_ASSOC,
            $eventIds
        );
    }

    /**
     * @param  string $workflowId
     * @return int
     */
    private function runCount(string $workflowId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM workflow_runs WHERE "workflowId" = ?',
            Enum::FETCH_ASSOC,
            [$workflowId]
        );

        return (int) $row['n'];
    }
}
