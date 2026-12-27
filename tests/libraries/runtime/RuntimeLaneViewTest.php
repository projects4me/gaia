<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the lane view runtime_lane (PP-007) on the test database: one row per configured lane, ready
 * versus leased versus future jobs, lag, and recent versus old dead jobs. Other rows of the shared database may sit
 * on the lane, so each test compares the row before and after inserting its own jobs, and deletes them afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeLaneViewTest extends TestCase
{
    private const LANE = 'bulk';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $tag;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->tag = 'lane-' . substr(md5(uniqid('', true)), 0, 12);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->db->execute('DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE kind = ?)', [$this->tag]);
        $this->db->execute('DELETE FROM workers WHERE host = ?', [$this->tag]);
        $this->db->execute('DELETE FROM capacity_calibrations WHERE starts_with(id, ?)', [$this->tag]);
        $this->db->execute('DELETE FROM jobs WHERE kind = ?', [$this->tag]);
        $this->db->execute('DELETE FROM runtime_keys WHERE starts_with("key", ?)', [$this->tag]);
        $this->db->close();
    }

    /**
     * The view lists exactly the configured lanes, so a lane without jobs reports zeros.
     *
     * @return void
     */
    public function testOneRowPerConfiguredLane()
    {
        $rows = $this->db->fetchAll('SELECT id FROM runtime_lane ORDER BY id', Enum::FETCH_COLUMN);
        $lanes = RuntimeConfig::fromSettings()->lanes();
        sort($lanes);

        $this->assertSame($lanes, $rows);
    }

    /**
     * Ready jobs are queued and due, leased jobs are counted apart, and a job due in the future is neither.
     *
     * @return void
     */
    public function testReadyLeasedAndFutureJobsAreCountedApart()
    {
        $before = $this->lane();
        $this->job('queued', '-10 minutes');
        $this->job('queued', '-1 minute');
        $this->job('queued', '+1 hour');
        $this->job('leased', '-1 hour');
        $this->job('succeeded', '-1 hour');
        $after = $this->lane();

        $this->assertSame(2, $after['readyJobs'] - $before['readyJobs']);
        $this->assertSame(1, $after['leasedJobs'] - $before['leasedJobs']);
        $this->assertSame($before['deadJobs'], $after['deadJobs']);
    }

    /**
     * The lag is the age of the oldest due job, and counts neither a future nor a leased job.
     *
     * @return void
     */
    public function testLagIsTheAgeOfTheOldestReadyJob()
    {
        $this->job('queued', '-3 hours');
        $this->job('queued', '-1 minute');
        $this->job('queued', '+1 hour');
        $this->job('leased', '-9 hours');
        $lag = $this->lane()['lagSeconds'];
        // Other rows may sit on the shared lane: the oldest due queued job, found without the view, is the reference.
        $expected = (int) $this->db->fetchColumn(
            'SELECT floor(extract(epoch FROM (now() AT TIME ZONE \'UTC\') - min("dueAt"))) FROM jobs'
            . ' WHERE lane = ? AND status = \'queued\' AND "dueAt" <= (now() AT TIME ZONE \'UTC\')',
            [self::LANE]
        );

        $this->assertGreaterThanOrEqual(3 * 3600, $lag);
        $this->assertEqualsWithDelta($expected, $lag, 5);
    }

    /**
     * A due job with a held key, in either key column, is held rather than ready and adds no lag; once the hold has
     * run out it is ready again (Runtime D-013).
     *
     * @return void
     */
    public function testHeldJobsAreNotReadyNorLagging()
    {
        $held = $this->tag . ':held';
        $this->db->execute(
            'INSERT INTO runtime_keys (id, "key", "heldUntil", reason) VALUES (?, ?, ?, \'test\')',
            [md5(uniqid('', true)), $held, gmdate('Y-m-d H:i:s', strtotime('+1 hour'))]
        );
        $before = $this->lane();
        $this->job('queued', '-400 days', null, $held);
        $this->job('queued', '-400 days', null, null, $held);
        $this->job('queued', '+1 hour', null, $held);
        $after = $this->lane();

        $this->assertSame(2, $after['heldJobs'] - $before['heldJobs']);
        $this->assertSame($before['readyJobs'], $after['readyJobs']);
        $this->assertLessThan(400 * 86400, $after['lagSeconds']);

        $this->db->execute(
            'UPDATE runtime_keys SET "heldUntil" = ? WHERE "key" = ?',
            [gmdate('Y-m-d H:i:s', strtotime('-1 second')), $held]
        );
        $expired = $this->lane();
        $this->assertSame($before['heldJobs'], $expired['heldJobs']);
        $this->assertSame(2, $expired['readyJobs'] - $before['readyJobs']);
        $this->assertGreaterThanOrEqual(400 * 86400, $expired['lagSeconds']);
    }

    /**
     * Dead jobs count in the total; only those that died in the last 15 minutes count as recent.
     *
     * @return void
     */
    public function testDeadJobsAreSplitIntoRecentAndTotal()
    {
        $before = $this->lane();
        $this->job('dead', '-1 hour', '-5 minutes');
        $this->job('dead', '-1 day', '-2 hours');
        $this->job('failed', '-1 hour', '-5 minutes');
        $after = $this->lane();

        $this->assertSame(1, $after['deadRecentJobs'] - $before['deadRecentJobs']);
        $this->assertSame(2, $after['deadJobs'] - $before['deadJobs']);
    }

    /**
     * The 15 minute window of recent dead jobs: 14 minutes is inside, 16 is outside, and a dead job without a finish
     * time is not recent.
     *
     * @return void
     */
    public function testRecentDeadWindowBoundary()
    {
        $before = $this->lane();
        $this->job('dead', '-1 hour', '-14 minutes');
        $this->job('dead', '-1 hour', '-16 minutes');
        $this->job('dead', '-1 hour');
        $after = $this->lane();

        $this->assertSame(1, $after['deadRecentJobs'] - $before['deadRecentJobs']);
        $this->assertSame(3, $after['deadJobs'] - $before['deadJobs']);
    }

    /**
     * Live workers count per lane; a stopped worker and one past the heartbeat deadline do not. With no calibration of
     * the lane the capacity is the workers x 3600, and the used seconds are the lane's attempts of the last hour.
     * A newest done calibration with 0 for the lane puts it on that fallback whatever other calibrations the
     * database holds.
     *
     * @return void
     */
    public function testWorkersCapacityAndUtilisationOfTheLastHour()
    {
        $this->calibration('done', 0, '+10 years');
        $before = $this->lane();
        $this->worker(self::LANE . ',agent', '-10 seconds');
        $this->worker(self::LANE, '-10 seconds', '-1 second');
        $this->worker(self::LANE, '-1 day');
        $job = $this->job('succeeded', '-1 hour');
        $this->attempt($job, 1800000, '-10 minutes');
        $this->attempt($job, 900000, '-3 hours');
        $after = $this->lane();

        $this->assertSame(1, $after['workers'] - $before['workers']);
        $this->assertSame(1800, $after['usedSecondsLastHour'] - $before['usedSecondsLastHour']);
        $this->assertSame($after['workers'] * 3600, $after['capacitySecondsPerHour']);
        $this->assertSame(
            (int) round(100 * $after['usedSecondsLastHour'] / $after['capacitySecondsPerHour']),
            $after['utilisationPercent']
        );
    }

    /**
     * The capacity is the latest done calibration's workerSecondsPerHour of the lane; a newer failed one, a deleted
     * one and a value of 0 are ignored, falling back to the workers x 3600. The percent is used over capacity.
     *
     * @return void
     */
    public function testCapacityComesFromTheLatestDoneCalibration()
    {
        $this->calibration('done', 7200, '+1 day');
        $this->calibration('failed', 100, '+1 day +1 second');
        $this->calibration('done', 100, '+1 day +2 seconds', true);
        $this->attempt($this->job('succeeded', '-1 hour'), 1800000, '-10 minutes');
        $after = $this->lane();
        $this->assertSame(7200, $after['capacitySecondsPerHour']);
        $this->assertSame((int) round(100 * $after['usedSecondsLastHour'] / 7200), $after['utilisationPercent']);

        $this->calibration('done', 0, '+1 day +3 seconds');
        $after = $this->lane();
        $this->assertSame($after['workers'] * 3600, $after['capacitySecondsPerHour']);
        $this->assertSame(
            $after['capacitySecondsPerHour'] === 0
                ? 0 : (int) round(100 * $after['usedSecondsLastHour'] / $after['capacitySecondsPerHour']),
            $after['utilisationPercent']
        );
    }

    /**
     * @return array The counts of the test lane
     */
    private function lane(): array
    {
        $row = $this->db->fetchOne('SELECT * FROM runtime_lane WHERE id = ?', Enum::FETCH_ASSOC, [self::LANE]);

        return array_map('intval', array_diff_key($row, ['id' => true]));
    }

    /**
     * @param string $status
     * @param string $dueAt A relative time, as strtotime reads it
     * @param string|null $finishedAt A relative time
     * @param string|null $concurrencyKey
     * @param string|null $groupKey
     * @return void
     */
    private function job(
        string $status,
        string $dueAt,
        ?string $finishedAt = null,
        ?string $concurrencyKey = null,
        ?string $groupKey = null
    ): string {
        $id = md5(uniqid('', true));
        $this->db->execute(
            'INSERT INTO jobs (id, lane, kind, priority, status, "dueAt", attempts, "maxAttempts", "finishedAt",'
            . ' "concurrencyKey", "groupKey", "createdAt")'
            . ' VALUES (?, ?, ?, 100, ?, ?, 0, 3, ?, ?, ?, (now() AT TIME ZONE \'UTC\'))',
            [
                $id,
                self::LANE,
                $this->tag,
                $status,
                gmdate('Y-m-d H:i:s', strtotime($dueAt)),
                $finishedAt === null ? null : gmdate('Y-m-d H:i:s', strtotime($finishedAt)),
                $concurrencyKey,
                $groupKey,
            ]
        );

        return $id;
    }

    /**
     * @param string $jobId
     * @param int $durationMs
     * @param string $startedAt A relative time
     * @return void
     */
    private function attempt(string $jobId, int $durationMs, string $startedAt): void
    {
        $this->db->execute(
            'INSERT INTO job_attempts (id, "jobId", attempt, outcome, "durationMs", "startedAt")'
            . ' VALUES (?, ?, 1, \'succeeded\', ?, ?)',
            [md5(uniqid('', true)), $jobId, $durationMs, gmdate('Y-m-d H:i:s', strtotime($startedAt))]
        );
    }

    /**
     * @param string $status
     * @param int $secondsPerHour The test lane's workerSecondsPerHour
     * @param string $createdAt A relative time
     * @param bool $deleted
     * @return void
     */
    private function calibration(string $status, int $secondsPerHour, string $createdAt, bool $deleted = false): void
    {
        $result = json_encode(['lanes' => [self::LANE => ['workerSecondsPerHour' => $secondsPerHour]]]);
        $this->db->execute(
            'INSERT INTO capacity_calibrations (id, status, result, "dateCreated", deleted) VALUES (?, ?, ?, ?, ?)',
            [$this->tag . substr(md5(uniqid('', true)), 0, 10), $status, $result, gmdate('Y-m-d H:i:s', strtotime($createdAt)), $deleted ? 1 : 0]
        );
    }

    /**
     * @param string $lanes
     * @param string $lastSeenAt A relative time
     * @param string|null $stoppedAt A relative time
     * @return void
     */
    private function worker(string $lanes, string $lastSeenAt, ?string $stoppedAt = null): void
    {
        $this->db->execute(
            'INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt", "stoppedAt")'
            . ' VALUES (?, ?, 1, ?, (now() AT TIME ZONE \'UTC\'), ?, ?)',
            [
                md5(uniqid('', true)),
                $this->tag,
                $lanes,
                gmdate('Y-m-d H:i:s', strtotime($lastSeenAt)),
                $stoppedAt === null ? null : gmdate('Y-m-d H:i:s', strtotime($stoppedAt)),
            ]
        );
    }
}
