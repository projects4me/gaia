<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Retention;

use Gaia\Libraries\Retention\RetentionCleanup;
use Gaia\Libraries\Retention\RetentionSettings;
use Gaia\Libraries\Retention\RetentionTargets;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the product history retention targets (Runtime D-012) on the test database. Rows are dated in
 * the year 2000 and the cleanup runs "now" in June 2000, so no other test's rows are old enough to be touched.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ProductHistoryRetentionTest extends TestCase
{
    private const NOW = '2000-06-01 00:00:00';

    private const OLD = '2000-01-01 00:00:00';

    private const RECENT = '2000-05-31 00:00:00';

    /**
     * Older than the 14 days of a successful delivery, within the 30 of a failed one.
     */
    private const MIDDLE = '2000-05-10 00:00:00';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string[] by table
     */
    private $ids = [];

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
    }

    protected function tearDown(): void
    {
        foreach ($this->ids as $table => $ids) {
            foreach ($ids as $id) {
                $this->db->execute('DELETE FROM ' . $table . ' WHERE id = ?', [$id]);
            }
        }
        foreach (['workflow_run_steps', 'run_tokens', 'workflow_actor_steps'] as $table) {
            foreach ($this->ids['workflow_runs'] ?? [] as $id) {
                $this->db->execute('DELETE FROM ' . $table . ' WHERE "runId" = ?', [$id]);
            }
        }
    }

    public function testOldFinishedRunsGoWithTheirStepsAndTokensWhileUnfinishedAndRecentOnesStay()
    {
        $completed = $this->makeRun('completed', self::OLD);
        $failed = $this->makeRun('failed', self::OLD);
        $cancelled = $this->makeRun('cancelled', self::OLD);
        $recent = $this->makeRun('completed', self::RECENT);
        $running = $this->makeRun('running', self::OLD);
        $waiting = $this->makeRun('waiting', self::OLD);
        $compensating = $this->makeRun('compensating', self::OLD);
        $step = $this->child('workflow_run_steps', $completed);
        $token = $this->child('run_tokens', $completed);
        $keptStep = $this->child('workflow_run_steps', $running);

        $this->cleanup();

        $this->assertSame([], $this->present('workflow_runs', [$completed, $failed, $cancelled]));
        $this->assertSame([], $this->present('workflow_run_steps', [$step]));
        $this->assertSame([], $this->present('run_tokens', [$token]));
        $this->assertSame(
            [$recent, $running, $waiting, $compensating],
            $this->present('workflow_runs', [$recent, $running, $waiting, $compensating])
        );
        $this->assertSame([$keptStep], $this->present('workflow_run_steps', [$keptStep]));
    }

    public function testAFinishedChildOfAnUnfinishedParentStays()
    {
        $parent = $this->makeRun('running', self::OLD);
        $child = $this->makeRun('completed', self::OLD, $parent);
        $finishedParent = $this->makeRun('completed', self::OLD);
        $finishedChild = $this->makeRun('completed', self::OLD, $finishedParent);

        $this->cleanup();

        $this->assertSame([$parent, $child], $this->present('workflow_runs', [$parent, $child]));
        $this->assertSame([], $this->present('workflow_runs', [$finishedParent, $finishedChild]));
    }

    public function testFailedDeliveriesSurvivePastFourteenDaysUntilThirty()
    {
        $succeededOld = $this->delivery('succeeded', self::MIDDLE);
        $businessOld = $this->delivery('business_outcome', self::MIDDLE);
        $succeededRecent = $this->delivery('succeeded', self::RECENT);
        $failedMiddle = $this->delivery('failed', self::MIDDLE);
        $failedOld = $this->delivery('failed', self::OLD);

        $this->cleanup();

        $this->assertSame([], $this->present('integration_deliveries', [$succeededOld, $businessOld, $failedOld]));
        $this->assertSame(
            [$succeededRecent, $failedMiddle],
            $this->present('integration_deliveries', [$succeededRecent, $failedMiddle])
        );
    }

    public function testHandledInboxRowsGoAndUnprocessedOrRecentOnesStay()
    {
        $processed = $this->inbox('processed', self::OLD);
        $ignored = $this->inbox('ignored', self::OLD);
        $received = $this->inbox('received', self::OLD);
        $recent = $this->inbox('processed', self::RECENT);

        $this->cleanup();

        $this->assertSame([], $this->present('integration_inbox', [$processed, $ignored]));
        $this->assertSame([$received, $recent], $this->present('integration_inbox', [$received, $recent]));
    }

    public function testOldConnectionTestsGoAndRecentOnesStay()
    {
        $old = $this->connectionTest(self::OLD);
        $recent = $this->connectionTest(self::RECENT);

        $this->cleanup();

        $this->assertSame([$recent], $this->present('integration_connection_tests', [$old, $recent]));
    }

    /**
     * Integrations D-011: a bucket idle for the period goes, whatever became of its connection (an idle bucket is full,
     * as a new one starts); a bucket in use stays.
     */
    public function testIdleRateBucketsGo()
    {
        $idle = $this->bucket('connection:' . create_guid(), self::OLD);
        $idleShared = $this->bucket('github-installation:' . create_guid(), self::OLD);
        $recent = $this->bucket('connection:' . create_guid(), self::RECENT);

        $this->cleanup();

        $this->assertSame([$recent], $this->present('integration_rate_buckets', [$idle, $idleShared, $recent]));
    }

    private function bucket(string $key, string $refilledAt): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO integration_rate_buckets (id, "key", millitokens, "refilledAt") VALUES (?, ?, 1000, ?)',
            [$id, $key, $refilledAt]
        );
        $this->ids['integration_rate_buckets'][] = $id;

        return $id;
    }

    private function cleanup(): void
    {
        $settings = new RetentionSettings();
        (new RetentionCleanup(RetentionTargets::all($this->db, $settings), $settings))
            ->run(new \DateTimeImmutable(self::NOW));
    }

    private function present(string $table, array $ids): array
    {
        $found = array_column($this->db->fetchAll(
            'SELECT id FROM ' . $table . ' WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            $ids
        ), 'id');

        return array_values(array_intersect($ids, $found));
    }

    private function makeRun(string $status, string $finishedAt, ?string $parent = null): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "triggerNodeId", "parentRunId", depth,'
            . ' status, "finishedAt", "dateCreated", "dateModified", deleted) VALUES (?, ?, 1, ?, ?, 0, ?, ?, ?, ?, false)',
            [$id, create_guid(), create_guid(), $parent, $status, $finishedAt, $finishedAt, $finishedAt]
        );
        $this->ids['workflow_runs'][] = $id;

        return $id;
    }

    private function child(string $table, string $runId): string
    {
        $id = create_guid();
        if ($table === 'run_tokens') {
            $this->db->execute(
                'INSERT INTO run_tokens (id, "runId", "nodeId", status, "dateCreated", "dateModified", deleted)'
                . ' VALUES (?, ?, ?, \'done\', ?, ?, false)',
                [$id, $runId, create_guid(), self::OLD, self::OLD]
            );
        } else {
            $this->db->execute(
                'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status,'
                . ' "dateCreated", "dateModified", deleted) VALUES (?, ?, 1, ?, \'action\', \'x\', \'done\', ?, ?, false)',
                [$id, $runId, create_guid(), self::OLD, self::OLD]
            );
        }
        $this->ids[$table][] = $id;

        return $id;
    }

    private function delivery(string $outcome, string $createdAt): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO integration_deliveries (id, "connectionId", "jobId", attempt, operation, outcome,'
            . ' "businessOutcome", "createdAt") VALUES (?, ?, ?, 1, \'retention.test\', ?, \'\', ?)',
            [$id, create_guid(), create_guid(), $outcome, $createdAt]
        );
        $this->ids['integration_deliveries'][] = $id;

        return $id;
    }

    private function inbox(string $status, string $receivedAt): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO integration_inbox (id, "connectionId", "workspaceId", "deliveryId", "eventType", payload,'
            . ' status, "receivedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, \'retention.test\', \'{}\', ?, ?, ?, ?, false)',
            [$id, create_guid(), create_guid(), create_guid(), $status, $receivedAt, $receivedAt, $receivedAt]
        );
        $this->ids['integration_inbox'][] = $id;

        return $id;
    }

    private function connectionTest(string $dateCreated): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO integration_connection_tests (id, "connectionId", status, "createdUser", "createdUserName", "dateCreated",'
            . ' "dateModified", deleted) VALUES (?, ?, \'ok\', ?, \'retention\', ?, ?, false)',
            [$id, create_guid(), create_guid(), $dateCreated, $dateCreated]
        );
        $this->ids['integration_connection_tests'][] = $id;

        return $id;
    }
}
