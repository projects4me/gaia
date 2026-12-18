<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the view run_attention (Workflows D-021) on the test database: a failed run is listed until it
 * is retried or replayed, and a waiting run is listed while one of its expected timers is past its expectBy. Each test
 * writes runs and jobs of its own (a lane of its own for the jobs) and deletes them afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunAttentionViewTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $lane;

    /**
     * @var string[]
     */
    private $runs = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->lane = 'ra' . substr(md5(uniqid('', true)), 0, 12);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $this->db->execute('DELETE FROM jobs WHERE lane = ?', [$this->lane]);
        foreach ($this->runs as $id) {
            $this->db->execute('DELETE FROM workflow_runs WHERE id = ?', [$id]);
        }
        $this->db->close();
    }

    /**
     * A failed run is listed with its finish time; retrying it (status running again) takes it off.
     *
     * @return void
     */
    public function testAFailedRunIsListedUntilItIsRetried()
    {
        $run = $this->workflowRun('failed', null, '2026-12-01 10:00:00');

        $row = $this->row($run);
        $this->assertNotNull($row, 'a failed run is listed');
        $this->assertSame('failed', $row['reason']);
        $this->assertSame('2026-12-01 10:00:00', $row['since']);
        $this->assertNull($row['deadline']);
        $this->assertSame($this->uuid('failed:' . $run), $row['id']);

        $this->db->execute('UPDATE workflow_runs SET status = ?, "finishedAt" = NULL WHERE id = ?', ['running', $run]);
        $this->assertNull($this->row($run), 'a retried run is running again');
    }

    /**
     * A failed run that a live run replays is not listed; once the replay is deleted it is again.
     *
     * @return void
     */
    public function testAReplayedFailedRunIsNotListed()
    {
        $run = $this->workflowRun('failed', null, '2026-12-01 10:00:00');
        $replay = $this->workflowRun('completed', $run, '2026-12-01 11:00:00');

        $this->assertNull($this->row($run), 'a replayed run is dealt with');
        $this->assertNull($this->row($replay));

        $this->db->execute('UPDATE workflow_runs SET deleted = true WHERE id = ?', [$replay]);
        $this->assertNotNull($this->row($run), 'a deleted replay does not count');
    }

    /**
     * A waiting run is overdue once a queued expected timer of it is past its expectBy, with the earliest late
     * timer's dueAt as the deadline; one with a timer not yet late, or whose late timer has been claimed, is not.
     *
     * @return void
     */
    public function testAWaitingRunIsOverdueWhileAnExpectedTimerIsLate()
    {
        $run = $this->workflowRun('waiting', null, null);
        $this->job($run, '-3 hours', '-2 hours');
        $later = $this->job($run, '-2 hours', '-1 hour');
        $onTime = $this->workflowRun('waiting', null, null);
        $this->job($onTime, '+1 hour', '+61 minutes');

        $row = $this->row($run);
        $this->assertNotNull($row, 'a waiting run past a deadline is listed');
        $this->assertSame('overdue', $row['reason']);
        $this->assertSame($this->uuid('overdue:' . $run), $row['id']);
        $this->assertLessThan(strtotime($row['since']), strtotime($row['deadline']), 'since is after the deadline');
        $this->assertSame(1, $this->rowCount($run), 'one row per run, for the earliest late timer');
        $this->assertNull($this->row($onTime), 'a timer not yet due is no promise broken');

        $this->db->execute('UPDATE jobs SET status = ? WHERE "runId" = ? AND id <> ?', ['leased', $run, $later]);
        $next = $this->row($run);
        $this->assertNotNull($next, 'the other late timer is still queued');
        $this->assertGreaterThan(
            strtotime($row['since']),
            strtotime($next['since']),
            'the row was the earliest late timer; the next one is later'
        );
        $this->assertGreaterThan(strtotime($row['deadline']), strtotime($next['deadline']));
        $this->db->execute('UPDATE jobs SET status = ? WHERE "runId" = ?', ['leased', $run]);
        $this->assertNull($this->row($run), 'a claimed timer has run');
    }

    /**
     * A failed run whose late timer is still queued is listed once, as failed: the overdue branch reads waiting runs.
     *
     * @return void
     */
    public function testOnlyWaitingRunsAreOverdue()
    {
        $run = $this->workflowRun('failed', null, '2026-12-01 10:00:00');
        $this->job($run, '-3 hours', '-2 hours');

        $this->assertSame(1, $this->rowCount($run));
        $this->assertSame('failed', $this->row($run)['reason']);
    }

    /**
     * @param string $status
     * @param string|null $replayOf
     * @param string|null $finishedAt
     * @return string The run's id
     */
    private function workflowRun(string $status, ?string $replayOf, ?string $finishedAt): string
    {
        $id = $this->uuid(random_bytes(16));
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "triggerNodeId", "replayOfRunId", depth,'
            . ' status, "finishedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, 1, ?, ?, 0, ?, ?, (now() AT TIME ZONE \'UTC\'), (now() AT TIME ZONE \'UTC\'), false)',
            [$id, $this->uuid(random_bytes(16)), $this->uuid(random_bytes(16)), $replayOf, $status, $finishedAt]
        );
        $this->runs[] = $id;

        return $id;
    }

    /**
     * A queued timer of the run, due and expected relative to now.
     *
     * @param string $runId
     * @param string $dueAt e.g. '-3 hours'
     * @param string $expectBy
     * @return string The job's id
     */
    private function job(string $runId, string $dueAt, string $expectBy): string
    {
        $id = $this->uuid(random_bytes(16));
        $utc = new \DateTimeZone('UTC');
        $this->db->execute(
            'INSERT INTO jobs (id, lane, kind, priority, status, "dueAt", "expectBy", attempts, "maxAttempts",'
            . ' "idempotencyKey", "runId", payload, "createdAt")'
            . ' VALUES (?, ?, \'workflow.timer\', 100, \'queued\', CAST(? AS timestamp), CAST(? AS timestamp), 0, 8, ?,'
            . ' ?, \'{}\', (now() AT TIME ZONE \'UTC\'))',
            [
                $id,
                $this->lane,
                (new \DateTimeImmutable($dueAt, $utc))->format('Y-m-d H:i:s'),
                (new \DateTimeImmutable($expectBy, $utc))->format('Y-m-d H:i:s'),
                'test-attention:' . $id,
                $runId,
            ]
        );

        return $id;
    }

    /**
     * @param string $runId
     * @return array|null The run's row in the view
     */
    private function row(string $runId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, reason, since, deadline FROM run_attention WHERE "runId" = ?',
            Enum::FETCH_ASSOC,
            [$runId]
        );

        return $row ?: null;
    }

    /**
     * @param string $runId
     * @return int The run's rows in the view
     */
    private function rowCount(string $runId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM run_attention WHERE "runId" = ?',
            Enum::FETCH_ASSOC,
            [$runId]
        );

        return (int) $row['n'];
    }

    /**
     * @param string $key
     * @return string The uuid form of the key's md5, as the view derives its ids
     */
    private function uuid(string $key): string
    {
        $hex = md5($key);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
