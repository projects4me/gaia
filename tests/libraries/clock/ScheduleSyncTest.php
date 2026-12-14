<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\ScheduleFireJobs;
use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Clock\ScheduleStore;
use Gaia\Libraries\Clock\ScheduleSync;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for ScheduleSync on the test database (Clock D-001): a sync creates and activates what the registry
 * lists, updates what changed, disables what is no longer listed and can be repeated. The tests sync the
 * `integration` owner type under a name prefix of their own, so no real schedule is touched, and use a fire lane of
 * their own.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleSyncTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $fireLane;

    /**
     * @var string
     */
    private $prefix;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->fireLane = 'ss' . $suffix;
        $this->prefix = 'test.sync.' . $suffix . '.';
        $this->cleanUp();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        while ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $this->cleanUp();
    }

    /**
     * @return void
     */
    public function testItCreatesAndActivatesTheListedSchedules()
    {
        $this->sync()->sync('integration', [$this->prefix . 'a' => $this->definition(3600), $this->prefix . 'b' => $this->definition(60)]);

        foreach (['a', 'b'] as $name) {
            $row = $this->row($name);
            $this->assertSame('active', $row['status']);
            $this->assertSame('integration', $row['ownerType']);
            $this->assertCount(1, $this->liveFireJobs($row['id']));
        }
    }

    /**
     * @return void
     */
    public function testItUpdatesAChangedScheduleAndKeepsAnUnchangedOne()
    {
        $sync = $this->sync();
        $sync->sync('integration', [$this->prefix . 'a' => $this->definition(3600), $this->prefix . 'b' => $this->definition(60)]);
        $first = $this->liveFireJobs($this->row('a')['id'])[0]['id'];
        $unchanged = $this->liveFireJobs($this->row('b')['id'])[0]['id'];

        $sync->sync('integration', [$this->prefix . 'a' => $this->definition(7200), $this->prefix . 'b' => $this->definition(60)]);

        $this->assertSame(7200, (int) $this->row('a')['intervalSeconds']);
        $jobs = $this->liveFireJobs($this->row('a')['id']);
        $this->assertCount(1, $jobs);
        $this->assertNotSame($first, $jobs[0]['id'], 'the changed timing replaced the fire job');
        $this->assertSame([$unchanged], array_column($this->liveFireJobs($this->row('b')['id']), 'id'));
    }

    /**
     * @return void
     */
    public function testItDisablesASystemScheduleNoLongerListedAndLeavesOtherOwnersAlone()
    {
        $sync = $this->sync();
        $sync->sync('integration', [$this->prefix . 'a' => $this->definition(3600), $this->prefix . 'b' => $this->definition(60)]);
        $sync->sync('workflownode', [$this->prefix . 'other' => $this->definition(60)]);

        $sync->sync('integration', [$this->prefix . 'a' => $this->definition(3600)]);

        $this->assertSame('active', $this->row('a')['status']);
        $this->assertSame('disabled', $this->row('b')['status']);
        $this->assertSame([], $this->liveFireJobs($this->row('b')['id']));
        $this->assertSame('active', $this->row('other')['status'], 'another owner type is not synced');
    }

    /**
     * Syncing again, on another connection as a second worker starting would, leaves one row and one live fire job.
     *
     * @return void
     */
    public function testRepeatedSyncsCreateOneRowAndOneFireJob()
    {
        $declared = [$this->prefix . 'a' => $this->definition(3600)];
        $this->sync()->sync('integration', $declared);
        $this->sync()->sync('integration', $declared);

        $this->assertSame(1, (int) $this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM schedules WHERE name LIKE ?',
            Enum::FETCH_ASSOC,
            [$this->prefix . '%']
        )['n']);
        $this->assertCount(1, $this->liveFireJobs($this->row('a')['id']));
    }

    /**
     * @return void
     */
    public function testAnInvalidDefinitionChangesNothing()
    {
        try {
            $this->sync()->sync('integration', [
                $this->prefix . 'a' => $this->definition(3600),
                $this->prefix . 'bad' => ['jobKind' => 'test.work', 'lane' => $this->fireLane],
            ]);
            $this->fail('A definition without timing must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
        }

        $this->assertFalse($this->db->isUnderTransaction());
        $this->assertFalse($this->db->fetchOne('SELECT 1 FROM schedules WHERE name LIKE ?', Enum::FETCH_ASSOC, [$this->prefix . '%']));
    }

    /**
     * @return void
     */
    public function testTheSystemRegistryDeclaresDocsReconcileHourlyInTheBulkLane()
    {
        $registry = require APP_PATH . ScheduleSync::FILE;

        $this->assertSame(3600, $registry['docs.reconcile']['intervalSeconds']);
        $this->assertSame('bulk', $registry['docs.reconcile']['lane']);
        $this->assertSame('docs.reconcile', $registry['docs.reconcile']['jobKind']);
        $this->assertSame('fire_once', $registry['docs.reconcile']['misfirePolicy']);
    }

    /**
     * @param  int $seconds
     * @return array
     */
    private function definition(int $seconds): array
    {
        return ['intervalSeconds' => $seconds, 'jobKind' => 'test.work', 'lane' => $this->fireLane, 'payload' => [], 'misfirePolicy' => 'fire_once'];
    }

    /**
     * @return ScheduleSync On the test's connection, with fire jobs on the test's lane
     */
    private function sync(): ScheduleSync
    {
        $config = new RuntimeConfig(['lanes' => [$this->fireLane]]);
        $store = new ScheduleStore($this->db);
        $schedules = new Schedules(
            $store,
            new ScheduleFireJobs(new PostgresJobQueue($this->db, $config), $this->fireLane),
            $config
        );

        return new ScheduleSync($this->db, $store, $schedules);
    }

    /**
     * @param  string $name Without the prefix
     * @return array
     */
    private function row(string $name): array
    {
        return $this->db->fetchOne('SELECT * FROM schedules WHERE name = ?', Enum::FETCH_ASSOC, [$this->prefix . $name]);
    }

    /**
     * @param  string $id
     * @return array[]
     */
    private function liveFireJobs(string $id): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM jobs WHERE kind = ? AND lane = ? AND "idempotencyKey" LIKE ? AND status IN (\'queued\', \'leased\')',
            Enum::FETCH_ASSOC,
            [ScheduleFireJobs::KIND, $this->fireLane, 'schedule:' . $id . ':%']
        );
    }

    /**
     * @return void
     */
    private function cleanUp(): void
    {
        $this->db->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane = ?)',
            [$this->fireLane]
        );
        $this->db->execute('DELETE FROM jobs WHERE lane = ?', [$this->fireLane]);
        $this->db->execute('DELETE FROM schedules WHERE name LIKE ?', [$this->prefix . '%']);
    }
}
