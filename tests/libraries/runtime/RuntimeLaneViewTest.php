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
    ): void {
        $this->db->execute(
            'INSERT INTO jobs (id, lane, kind, priority, status, "dueAt", attempts, "maxAttempts", "finishedAt",'
            . ' "concurrencyKey", "groupKey", "createdAt")'
            . ' VALUES (?, ?, ?, 100, ?, ?, 0, 3, ?, ?, ?, (now() AT TIME ZONE \'UTC\'))',
            [
                md5(uniqid('', true)),
                self::LANE,
                $this->tag,
                $status,
                gmdate('Y-m-d H:i:s', strtotime($dueAt)),
                $finishedAt === null ? null : gmdate('Y-m-d H:i:s', strtotime($finishedAt)),
                $concurrencyKey,
                $groupKey,
            ]
        );
    }
}
