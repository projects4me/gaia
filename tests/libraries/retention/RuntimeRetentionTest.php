<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Retention;

use Gaia\Libraries\Retention\OutboxRetention;
use Gaia\Libraries\Retention\RetentionBatchScope;
use Gaia\Libraries\Retention\RetentionCleanup;
use Gaia\Libraries\Retention\RetentionSettings;
use Gaia\Libraries\Retention\RetentionTarget;
use Gaia\Libraries\Retention\RetentionTargets;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the runtime retention targets on the test database (Runtime D-011): old finished jobs with
 * their attempts, dispatched outbox rows and stopped workers go; live jobs, undispatched outbox rows and recent rows
 * stay. The rows are dated in the year 2000 and the cleanup runs "now" in June 2000, so no other test's rows are old
 * enough to be touched.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeRetentionTest extends TestCase
{
    private const NOW = '2000-06-01 00:00:00';

    private const OLD = '2000-01-01 00:00:00';

    private const RECENT = '2000-05-31 00:00:00';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string[] by table
     */
    private $ids = ['jobs' => [], 'job_attempts' => [], 'outbox' => [], 'workers' => []];

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
    }

    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        foreach ($this->ids as $table => $ids) {
            foreach ($ids as $id) {
                $this->db->execute('DELETE FROM ' . $table . ' WHERE id = ?', [$id]);
            }
        }
    }

    public function testOldFinishedJobsAndTheirAttemptsGoWhileLiveAndRecentJobsStay()
    {
        $succeeded = $this->job('succeeded', self::OLD);
        $cancelled = $this->job('cancelled', self::OLD);
        $deadOld = $this->job('dead', '1999-12-01 00:00:00');
        $deadWithinItsPeriod = $this->job('dead', '2000-05-15 00:00:00');
        $recent = $this->job('succeeded', self::RECENT);
        $queued = $this->job('queued', self::OLD);
        $leased = $this->job('leased', self::OLD);
        $failed = $this->job('failed', self::OLD);
        $oldAttempt = $this->attempt($succeeded);
        $keptAttempt = $this->attempt($leased);

        $this->cleanup()->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame([], $this->present('jobs', [$succeeded, $cancelled, $deadOld]));
        $this->assertSame([], $this->present('job_attempts', [$oldAttempt]));
        $this->assertSame(
            [$deadWithinItsPeriod, $recent, $queued, $leased, $failed],
            $this->present('jobs', [$deadWithinItsPeriod, $recent, $queued, $leased, $failed])
        );
        $this->assertSame([$keptAttempt], $this->present('job_attempts', [$keptAttempt]));
    }

    public function testDispatchedOutboxRowsGoAndUndispatchedOrRecentOnesStay()
    {
        $dispatched = $this->outbox(self::OLD);
        $undispatched = $this->outbox(null);
        $recent = $this->outbox(self::RECENT);

        $this->cleanup()->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame([$undispatched, $recent], $this->present('outbox', [$dispatched, $undispatched, $recent]));
    }

    public function testWorkersSilentOrStoppedLongerThanThePeriodGo()
    {
        $stopped = $this->worker(self::OLD, self::OLD);
        $silent = $this->worker(self::OLD, null);
        $running = $this->worker(self::RECENT, null);
        $stoppedRecently = $this->worker(self::RECENT, self::RECENT);

        $this->cleanup()->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame(
            [$running, $stoppedRecently],
            $this->present('workers', [$stopped, $silent, $running, $stoppedRecently])
        );
    }

    public function testATargetBiggerThanABatchIsCleanedInSeveralBatches()
    {
        $jobs = [$this->job('succeeded', self::OLD), $this->job('succeeded', self::OLD), $this->job('succeeded', self::OLD)];
        $settings = new RetentionSettings(['batchSize' => 2]);

        $result = (new RetentionCleanup(RetentionTargets::all($this->db, $settings), $settings))
            ->run(new \DateTimeImmutable(self::NOW));

        $this->assertGreaterThanOrEqual(3, $result['removed']['jobsSucceeded']);
        $this->assertSame([], $this->present('jobs', $jobs));
    }

    public function testInATransactionAFailingTargetIsRolledBackAloneAndTheNextOneStillDeletes()
    {
        $dispatched = $this->outbox(self::OLD);
        $broken = new class implements RetentionTarget {
            public function name(): string
            {
                return 'broken';
            }

            public function periodDays(): int
            {
                return 1;
            }

            public function deleteBatch(\DateTimeImmutable $cutoff, int $limit): int
            {
                \Phalcon\Di\Di::getDefault()->get('db')->execute('DELETE FROM retention_no_such_table');

                return 0;
            }
        };
        $settings = new RetentionSettings();

        $this->db->begin();
        $result = (new RetentionCleanup(
            [$broken, new OutboxRetention($this->db, 7)],
            $settings,
            new RetentionBatchScope($this->db)
        ))->run(new \DateTimeImmutable(self::NOW));
        $this->db->commit();

        $this->assertArrayHasKey('broken', $result['failed']);
        $this->assertSame([], $this->present('outbox', [$dispatched]));
    }

    /**
     * @return RetentionCleanup With the configured targets and default periods.
     */
    private function cleanup(): RetentionCleanup
    {
        $settings = new RetentionSettings();

        return new RetentionCleanup(RetentionTargets::all($this->db, $settings), $settings);
    }

    /**
     * @param  string   $table
     * @param  string[] $ids
     * @return string[] The ids still in the table, in the given order.
     */
    private function present(string $table, array $ids): array
    {
        $found = array_column($this->db->fetchAll(
            'SELECT id FROM ' . $table . ' WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            $ids
        ), 'id');

        return array_values(array_intersect($ids, $found));
    }

    /**
     * @param  string $status
     * @param  string $finishedAt Set whatever the status, so only the status keeps a live job.
     * @return string
     */
    private function job(string $status, string $finishedAt): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO jobs (id, lane, kind, priority, status, "dueAt", attempts, "maxAttempts", "idempotencyKey",'
            . ' payload, "createdAt", "finishedAt") VALUES (?, \'bulk\', \'retention.test\', 100, ?, ?, 1, 8, ?, \'{}\','
            . ' ?, ?)',
            [$id, $status, $finishedAt, 'retention.test:' . $id, $finishedAt, $finishedAt]
        );
        $this->ids['jobs'][] = $id;

        return $id;
    }

    /**
     * @param  string $jobId
     * @return string
     */
    private function attempt(string $jobId): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO job_attempts (id, "jobId", attempt, outcome, "startedAt") VALUES (?, ?, 1, \'succeeded\', ?)',
            [$id, $jobId, self::OLD]
        );
        $this->ids['job_attempts'][] = $id;

        return $id;
    }

    /**
     * @param  string|null $dispatchedAt
     * @return string
     */
    private function outbox(?string $dispatchedAt): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", payload, origin, "createdAt", "dispatchedAt")'
            . ' VALUES (?, ?, \'retention.test\', \'{}\', \'{}\', ?, CAST(? AS timestamp))',
            [$id, create_guid(), self::OLD, $dispatchedAt]
        );
        $this->ids['outbox'][] = $id;

        return $id;
    }

    /**
     * @param  string      $lastSeenAt
     * @param  string|null $stoppedAt
     * @return string
     */
    private function worker(string $lastSeenAt, ?string $stoppedAt): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt", "stoppedAt")'
            . ' VALUES (?, \'retention-test\', 1, \'bulk\', ?, ?, CAST(? AS timestamp))',
            [$id, self::OLD, $lastSeenAt, $stoppedAt]
        );
        $this->ids['workers'][] = $id;

        return $id;
    }
}
