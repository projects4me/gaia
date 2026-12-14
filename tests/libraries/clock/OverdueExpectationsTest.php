<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\OverdueExpectations;
use Gaia\Libraries\Clock\ScheduleFireJobs;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the overdue view runtime_overdue (Clock D-003) on the test database, read through
 * OverdueExpectations: each kind of promise shows up when it is late and is gone once it is met, and the view reads
 * live rows through its partial indexes. The view is built with the default graces (60 s; heartbeat deadline 120 s).
 * Other rows of the shared database may be overdue too, so each test compares the counts before and after and checks
 * its own subject. Each test uses lanes and names of its own and deletes its rows afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OverdueExpectationsTest extends TestCase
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
     * @var string
     */
    private $suffix;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->lane = 'od' . $this->suffix;
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $this->db->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane = ?)',
            [$this->lane]
        );
        $this->db->execute('DELETE FROM jobs WHERE lane = ?', [$this->lane]);
        $this->db->execute('DELETE FROM schedules WHERE name LIKE ?', ['test.' . $this->suffix . '.%']);
        $this->db->execute('DELETE FROM clock_state WHERE subscriber LIKE ?', ['test-' . $this->suffix . '%']);
        $this->db->execute('DELETE FROM workers WHERE host = ?', ['test-' . $this->suffix]);
        $this->db->close();
    }

    /**
     * An expected timer whose expectBy (dueAt plus the 60 s timer grace) has passed is a timer.fire; once it has run
     * it is gone, and a failed attempt clears its expectBy. A job queued without the option has no expectBy
     * and is never one.
     *
     * @return void
     */
    public function testTimerFireShowsWhenAnExpectedTimerIsLateAndGoesWhenItRuns()
    {
        $before = $this->counts();
        $late = $this->enqueue(['dueAt' => new \DateTimeImmutable('-10 minutes'), 'expected' => true]);
        $this->enqueue(['dueAt' => new \DateTimeImmutable('-10 minutes')]);
        $notYet = $this->enqueue(['dueAt' => new \DateTimeImmutable('-30 seconds'), 'expected' => true]);

        $this->assertNotNull($late['expectBy']);
        $this->assertSame(
            60,
            strtotime($late['expectBy']) - strtotime($late['dueAt']),
            'expectBy is dueAt plus the timer grace'
        );
        $this->assertDelta($before, [OverdueExpectations::TIMER_FIRE => 1]);
        $this->assertOverdue(OverdueExpectations::TIMER_FIRE, $late['id']);
        $this->assertNotOverdue(OverdueExpectations::TIMER_FIRE, $notYet['id']);

        $queue = $this->queue();
        $claimed = $queue->claim($this->lane, 'test-worker', 10);
        $this->assertCount(3, $claimed);
        $this->assertDelta($before, [], 'a claimed timer has run');

        // A failed attempt clears expectBy: the timer ran, and its retry is not a new promise.
        $queue->fail($late['id'], 'test-worker', new \DateTimeImmutable(), new \RuntimeException('test failure'));
        $failed = $this->db->fetchOne('SELECT "expectBy" FROM jobs WHERE id = ?', Enum::FETCH_ASSOC, [$late['id']]);
        $this->assertNull($failed['expectBy']);
        $this->db->begin();
        foreach ($claimed as $job) {
            if ($job['id'] !== $late['id']) {
                $this->assertTrue($queue->succeed($job['id'], 'test-worker', new \DateTimeImmutable()));
            }
        }
        $this->db->commit();

        $this->assertDelta($before, []);
        $this->assertNotOverdue(OverdueExpectations::TIMER_FIRE, $late['id']);
    }

    /**
     * A leased job whose lease expired more than the 60 s lease grace ago is a job.lease; once its lease is renewed
     * it is gone.
     *
     * @return void
     */
    public function testJobLeaseShowsWhenAnExpiredLeaseIsNotReclaimedAndGoesWhenRenewed()
    {
        $before = $this->counts();
        $job = $this->enqueue([]);
        $this->assertCount(1, $this->queue()->claim($this->lane, 'test-worker', 1));
        $this->db->execute(
            'UPDATE jobs SET "leaseExpiresAt" = (now() AT TIME ZONE \'UTC\') - interval \'5 minutes\' WHERE id = ?',
            [$job['id']]
        );

        $this->assertDelta($before, [OverdueExpectations::JOB_LEASE => 1]);
        $this->assertOverdue(OverdueExpectations::JOB_LEASE, $job['id']);

        $this->assertTrue($this->queue()->renewLease($job['id'], 'test-worker'));

        $this->assertDelta($before, []);
        $this->assertNotOverdue(OverdueExpectations::JOB_LEASE, $job['id']);
    }

    /**
     * An active schedule is a schedule.fire when its nextDueAt is more than the 60 s schedule grace ago, or when it has
     * no live fire job for its nextDueAt; once its fire job for a coming slot is there, it is gone. A paused schedule
     * is never one.
     *
     * @return void
     */
    public function testScheduleFireShowsWhenAScheduleIsLateOrHasNoFireJobAndGoesWhenItHasOne()
    {
        $before = $this->counts();
        $late = $this->schedule('late', 'active', new \DateTimeImmutable('-10 minutes'));
        $orphan = $this->schedule('orphan', 'active', new \DateTimeImmutable('+10 minutes'));
        $this->schedule('paused', 'paused', new \DateTimeImmutable('-10 minutes'));

        $this->assertDelta($before, [OverdueExpectations::SCHEDULE_FIRE => 2]);
        $this->assertOverdue(OverdueExpectations::SCHEDULE_FIRE, $late);
        $this->assertOverdue(OverdueExpectations::SCHEDULE_FIRE, $orphan);

        $slot = new \DateTimeImmutable('+5 minutes');
        $this->db->begin();
        (new ScheduleFireJobs($this->queue(), $this->lane))->enqueue($late, $slot);
        (new ScheduleFireJobs($this->queue(), $this->lane))->enqueue($orphan, $slot);
        $this->db->commit();
        $this->db->execute(
            'UPDATE schedules SET "nextDueAt" = CAST(? AS timestamp) WHERE id IN (?, ?)',
            [ScheduleFireJobs::slot($slot), $late, $orphan]
        );

        $this->assertDelta($before, []);
        $this->assertNotOverdue(OverdueExpectations::SCHEDULE_FIRE, $late);
        $this->assertNotOverdue(OverdueExpectations::SCHEDULE_FIRE, $orphan);
    }

    /**
     * A clock subscriber whose last tick is older than 3 times its interval is a clock.tick; a fresh tick clears it.
     *
     * @return void
     */
    public function testClockTickShowsWhenTheClockIsSilentAndGoesWithATick()
    {
        $before = $this->counts();
        $id = self::uuid();
        $this->db->execute(
            'INSERT INTO clock_state (id, subscriber, "sequence", "at", "intervalSeconds", "lastTickAt", deleted)'
            . ' VALUES (?, ?, 1, (now() AT TIME ZONE \'UTC\'), 1,'
            . ' (now() AT TIME ZONE \'UTC\') - interval \'5 seconds\', false)',
            [$id, 'test-' . $this->suffix]
        );

        $this->assertDelta($before, [OverdueExpectations::CLOCK_TICK => 1]);
        $this->assertOverdue(OverdueExpectations::CLOCK_TICK, $id);

        $this->db->execute('UPDATE clock_state SET "lastTickAt" = (now() AT TIME ZONE \'UTC\') WHERE id = ?', [$id]);

        $this->assertDelta($before, []);
        $this->assertNotOverdue(OverdueExpectations::CLOCK_TICK, $id);
    }

    /**
     * A running worker without a heartbeat for longer than the 120 s deadline is a worker.heartbeat; a stopped worker
     * is never one, so stopping it clears it.
     *
     * @return void
     */
    public function testWorkerHeartbeatShowsWhenAWorkerIsSilentAndGoesWhenItStops()
    {
        $before = $this->counts();
        $id = self::uuid();
        $this->db->execute(
            'INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt")'
            . ' VALUES (?, ?, 1, ?, (now() AT TIME ZONE \'UTC\') - interval \'1 hour\','
            . ' (now() AT TIME ZONE \'UTC\') - interval \'10 minutes\')',
            [$id, 'test-' . $this->suffix, $this->lane]
        );

        $this->assertDelta($before, [OverdueExpectations::WORKER_HEARTBEAT => 1]);
        $this->assertOverdue(OverdueExpectations::WORKER_HEARTBEAT, $id);

        $this->db->execute('UPDATE workers SET "stoppedAt" = (now() AT TIME ZONE \'UTC\') WHERE id = ?', [$id]);

        $this->assertDelta($before, []);
        $this->assertNotOverdue(OverdueExpectations::WORKER_HEARTBEAT, $id);
    }

    /**
     * With sequential scans priced out (so the tiny test tables do not hide the plan), the view reads jobs, schedules
     * and workers only through indexes: it never scans their history. On near-empty tables the job.lease branch may
     * take either partial index of leased jobs (leased_leaseExpiresAt or leased_concurrencyKey), so only the other
     * branches' indexes are named. clock_state holds one row per subscriber and is read whole.
     *
     * @return void
     */
    public function testTheViewReadsLiveRowsThroughIndexes()
    {
        $this->db->begin();
        $this->db->execute('SET LOCAL enable_seqscan = off');
        $plan = implode("\n", array_column(
            $this->db->fetchAll(
                'EXPLAIN SELECT kind, count(*) FROM runtime_overdue GROUP BY kind',
                Enum::FETCH_ASSOC
            ),
            'QUERY PLAN'
        ));
        $this->db->rollback();

        foreach (['jobs', 'schedules', 'workers'] as $table) {
            $this->assertDoesNotMatchRegularExpression('/Seq Scan on ' . $table . '\b/', $plan, $plan);
        }
        // The jobs branches are not pinned to one index: on a near-empty table the planner may pick another partial
        // index on live jobs (jobs_claim, jobs_leased_concurrencyKey); the no-Seq-Scan check above is what counts.
        foreach (['schedules_active_nextDueAt', 'workers_running'] as $index) {
            $this->assertStringContainsString(strtolower($index), strtolower($plan), $plan);
        }
    }

    /**
     * @param array $options NewJob options
     * @return array The queued job's row
     */
    private function enqueue(array $options): array
    {
        $this->db->begin();
        $job = $this->queue()->enqueue(new NewJob($this->lane, 'test.overdue', [], $options));
        $this->db->commit();

        return $job;
    }

    /**
     * @param string $name
     * @param string $status
     * @param \DateTimeImmutable $nextDueAt
     * @return string The schedule's id
     */
    private function schedule(string $name, string $status, \DateTimeImmutable $nextDueAt): string
    {
        $id = self::uuid();
        $this->db->execute(
            'INSERT INTO schedules (id, name, "ownerType", "intervalSeconds", timezone, "jobKind", lane, payload,'
            . ' "misfirePolicy", status, "nextDueAt", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, \'system\', 600, \'UTC\', \'test.overdue\', ?, \'{}\', \'fire_once\', ?,'
            . ' CAST(? AS timestamp), (now() AT TIME ZONE \'UTC\'), (now() AT TIME ZONE \'UTC\'))',
            [$id, 'test.' . $this->suffix . '.' . $name, $this->lane, $status, ScheduleFireJobs::slot($nextDueAt)]
        );

        return $id;
    }

    /**
     * @return string A random uuid
     */
    private static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /**
     * @return PostgresJobQueue
     */
    private function queue(): PostgresJobQueue
    {
        return new PostgresJobQueue($this->db, new RuntimeConfig(['lanes' => [$this->lane]]));
    }

    /**
     * @return int[]
     */
    private function counts(): array
    {
        return (new OverdueExpectations($this->db))->counts();
    }

    /**
     * @param int[] $before The counts before the test's rows
     * @param int[] $delta The rows the test added, by kind; 0 for kinds not named
     * @param string $message
     * @return void
     */
    private function assertDelta(array $before, array $delta, string $message = ''): void
    {
        $expected = [];
        foreach ($before as $kind => $count) {
            $expected[$kind] = $count + ($delta[$kind] ?? 0);
        }
        $this->assertSame($expected, $this->counts(), $message);
    }

    /**
     * @param string $kind
     * @param string $subjectId
     * @return void
     */
    private function assertOverdue(string $kind, string $subjectId): void
    {
        $this->assertSame(1, $this->overdueRows($kind, $subjectId), "{$kind} {$subjectId} is overdue");
    }

    /**
     * @param string $kind
     * @param string $subjectId
     * @return void
     */
    private function assertNotOverdue(string $kind, string $subjectId): void
    {
        $this->assertSame(0, $this->overdueRows($kind, $subjectId), "{$kind} {$subjectId} is not overdue");
    }

    /**
     * @param string $kind
     * @param string $subjectId
     * @return int
     */
    private function overdueRows(string $kind, string $subjectId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM runtime_overdue WHERE kind = ? AND "subjectId" = ?',
            Enum::FETCH_ASSOC,
            [$kind, $subjectId]
        );

        return (int) $row['n'];
    }
}
