<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Runtime\OutboxWriter;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ActiveTriggerNodes;
use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\ScheduleTriggerEvents;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowSchedules;
use Gaia\Libraries\Workflows\WorkflowSnapshot;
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

        $this->published($workflowId);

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
        $this->published($workflowId);

        $this->db->execute('UPDATE workflow_nodes SET deleted = true WHERE id = ?', [$old]);
        $new = $this->scheduleNode($workflowId, ['cron' => '0 * * * *']);
        $this->published($workflowId);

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
        $this->published($first);
        $this->published($second);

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
        $this->publish($workflowId);
        $this->publish($otherId);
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
     * The schedule is the published version's: a draft change is not scheduled until it is published (PP-015).
     *
     * @return void
     */
    public function testTheScheduleFollowsThePublishedVersionNotTheDraft()
    {
        $workflowId = $this->workflow('Active');
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $this->published($workflowId);

        $this->db->execute(
            'UPDATE workflow_nodes SET config = ? WHERE id = ?',
            [json_encode(['cron' => '0 * * * *']), $nodeId]
        );
        $this->saved($workflowId);
        $this->assertSame('*/5 * * * *', $this->schedule($workflowId, $nodeId)['expression'], 'the draft is not live');

        $this->published($workflowId);
        $this->assertSame('0 * * * *', $this->schedule($workflowId, $nodeId)['expression'], 'publishing re-syncs');
    }

    /**
     * Deleting a schedule trigger from the draft of an Active workflow changes nothing live until the draft is
     * published; publishing the draft without it disables its schedule, and publishing it back restores the schedule.
     *
     * @return void
     */
    public function testDeletingTheTriggerFromTheDraftDisablesTheScheduleOnPublishAndRepublishingRestoresIt()
    {
        $workflowId = $this->workflow('Active');
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $this->published($workflowId);

        $this->db->execute('UPDATE workflow_nodes SET deleted = true WHERE id = ?', [$nodeId]);
        $this->saved($workflowId);
        $this->assertSame('active', $this->schedule($workflowId, $nodeId)['status'], 'the draft is not live');

        $this->published($workflowId);
        $row = $this->schedule($workflowId, $nodeId);
        $this->assertSame('disabled', $row['status']);
        $this->assertSame([], $this->liveFireJobs($row['id']));

        $this->db->execute('UPDATE workflow_nodes SET deleted = false WHERE id = ?', [$nodeId]);
        $this->published($workflowId);
        $row = $this->schedule($workflowId, $nodeId);
        $this->assertSame('active', $row['status']);
        $this->assertNotNull($row['nextDueAt']);
        $this->assertCount(1, $this->liveFireJobs($row['id']));
    }

    /**
     * ActiveTriggerNodes reads the latest live version of each Active workflow: a draft-only node is not a trigger, a
     * soft-deleted latest version falls back to the one before it, and the workflow filter keeps other workflows out.
     *
     * @return void
     */
    public function testTriggerNodesComeFromTheLatestLiveVersion()
    {
        $workflowId = $this->workflow('Active');
        $other = $this->workflow('Active');
        $this->scheduleNode($other, ['cron' => '0 0 * * *']);
        $this->publish($other);
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $nodes = new ActiveTriggerNodes();
        $this->assertSame([], $nodes->ofKind('schedule', $workflowId), 'a draft-only trigger node starts nothing');

        $this->publish($workflowId);
        $first = $nodes->ofKind('schedule', $workflowId);
        $this->assertCount(1, $first);
        $this->assertSame($nodeId, $first[0]['nodeId']);
        $this->assertSame(1, $first[0]['versionNumber']);

        $this->db->execute(
            'UPDATE workflow_nodes SET config = ? WHERE id = ?',
            [json_encode(['cron' => '0 * * * *']), $nodeId]
        );
        $this->publish($workflowId);
        $second = $nodes->ofKind('schedule', $workflowId);
        $this->assertSame(2, $second[0]['versionNumber']);
        $this->assertSame('0 * * * *', $second[0]['config']['cron']);
        $this->assertNotSame($first[0]['versionId'], $second[0]['versionId']);

        $this->db->execute(
            'UPDATE workflow_versions SET deleted = true WHERE id = ?',
            [$second[0]['versionId']]
        );
        $fallback = $nodes->ofKind('schedule', $workflowId);
        $this->assertSame($first[0]['versionId'], $fallback[0]['versionId'], 'a deleted version falls back');

        $this->db->execute('UPDATE workflows SET status = ? WHERE id = ?', ['Disabled', $workflowId]);
        $this->assertSame([], $nodes->ofKind('schedule', $workflowId), 'a workflow not Active has no triggers');
        $this->assertSame([$other], array_values(array_unique(array_column(
            array_filter($nodes->ofKind('schedule'), function ($node) use ($other, $workflowId) {
                return in_array($node['workflowId'], [$other, $workflowId], true);
            }),
            'workflowId'
        ))));
    }

    /**
     * @return void
     */
    public function testASlotOfAWorkflowNoLongerActiveRaisesNothingAndDisablesItsSchedule()
    {
        $workflowId = $this->workflow('Active');
        $nodeId = $this->scheduleNode($workflowId, ['cron' => '*/5 * * * *']);
        $this->published($workflowId);
        $this->db->execute('UPDATE workflows SET deleted = true WHERE id = ?', [$workflowId]);

        $slot = new \DateTimeImmutable('2026-12-14 08:05:00', new \DateTimeZone('UTC'));
        $this->assertSame([], $this->events()->raise($workflowId, $nodeId, $slot));
        $this->assertSame('disabled', $this->schedule($workflowId, $nodeId)['status']);
    }

    /**
     * Publish the workflow's draft as its next version and sync its schedules, as publishing does.
     *
     * @param  string $workflowId
     * @return void
     */
    private function published(string $workflowId): void
    {
        $this->publish($workflowId);
        $this->saved($workflowId);
    }

    /**
     * Write the workflow's draft as its next version (what WorkflowPublisher records).
     *
     * @param  string $workflowId
     * @return void
     */
    private function publish(string $workflowId): void
    {
        $reader = new WorkflowGraphReader();
        $snapshots = new WorkflowSnapshot();
        $graph = $snapshots->build($reader->nodes($workflowId), $reader->edges($workflowId));
        $number = (int) $this->db->fetchColumn(
            'SELECT COALESCE(MAX(number), 0) + 1 FROM workflow_versions WHERE "workflowId" = ?',
            [$workflowId]
        );
        $this->db->execute(
            'INSERT INTO workflow_versions (id, "workflowId", number, graph, "graphHash", "publishedBy", "publishedAt",'
            . ' deleted) VALUES (?, ?, ?, ?, ?, ?, now(), false)',
            [
                create_guid(), $workflowId, $number, $snapshots->encode($graph), $snapshots->hash($graph),
                $this->userId,
            ]
        );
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
