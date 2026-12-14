<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\ScheduleFireJobs;
use Gaia\Libraries\Clock\ScheduleSource;
use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Clock\ScheduleStore;
use Gaia\Libraries\Clock\ScheduleSync;
use Gaia\Libraries\Clock\TimerSource;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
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
     * Each sync of syncAll runs on its own: a failing registry or source does not stop the others, and the first
     * failure is rethrown once all were tried.
     *
     * @return void
     */
    public function testSyncAllTriesEverySourceAndRethrowsTheFirstFailure()
    {
        $registry = tempnam(sys_get_temp_dir(), 'registry');
        file_put_contents($registry, '<?php throw new \RuntimeException("registry broken");');
        $failing = $this->source('failing', function () {
            throw new \RuntimeException('source broken');
        });
        $declared = [$this->prefix . 'a' => $this->definition(3600)];
        $working = $this->source('integration', function () use ($declared) {
            return $declared;
        });

        try {
            $this->sync([$failing, $working])->syncAll($registry);
            $this->fail('syncAll rethrows the first failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('registry broken', $e->getMessage());
        } finally {
            unlink($registry);
        }

        $this->assertSame('active', $this->row('a')['status'], 'the working source synced after the failures');
    }

    /**
     * After the schedules, syncAll runs each timer source in a transaction of its own on the sync's connection; one
     * that fails does not stop the others and is rethrown.
     *
     * @return void
     */
    public function testSyncAllRunsEachTimerSourceInATransactionOfItsOwn()
    {
        $registry = tempnam(sys_get_temp_dir(), 'registry');
        file_put_contents($registry, '<?php return [];');
        $calls = [];
        $failing = $this->timerSource(function (AdapterInterface $db) use (&$calls) {
            $calls[] = ['failing', $db->isUnderTransaction()];
            throw new \RuntimeException('timers broken');
        });
        $working = $this->timerSource(function (AdapterInterface $db) use (&$calls) {
            $calls[] = ['working', $db->isUnderTransaction()];
        });
        $config = new RuntimeConfig(['lanes' => [$this->fireLane]]);
        $store = new ScheduleStore($this->db);
        $sync = new ScheduleSync(
            $this->db,
            $store,
            new Schedules($store, new ScheduleFireJobs(new PostgresJobQueue($this->db, $config), $this->fireLane), $config),
            [],
            [$failing, $working]
        );

        try {
            $sync->syncAll($registry);
            $this->fail('syncAll rethrows the timer source failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('timers broken', $e->getMessage());
        } finally {
            unlink($registry);
        }

        $this->assertSame([['failing', true], ['working', true]], $calls);
        $this->assertFalse($this->db->isUnderTransaction(), 'each transaction is closed');
    }

    /**
     * @param  callable $queue
     * @return TimerSource
     */
    private function timerSource(callable $queue): TimerSource
    {
        return new class($queue) implements TimerSource {
            private $queue;

            public function __construct(callable $queue)
            {
                $this->queue = $queue;
            }

            public function queueMissing(AdapterInterface $db): void
            {
                ($this->queue)($db);
            }
        };
    }

    /**
     * syncWithin with a prefix only disables the owner type's schedules whose name starts with it.
     *
     * @return void
     */
    public function testSyncWithinAPrefixLeavesOtherNamesAlone()
    {
        $sync = $this->sync();
        $sync->sync('integration', [$this->prefix . 'x.a' => $this->definition(3600), $this->prefix . 'y.b' => $this->definition(60)]);

        $this->db->begin();
        $sync->syncWithin('integration', [], $this->prefix . 'x.');
        $this->db->commit();

        $this->assertSame('disabled', $this->row('x.a')['status']);
        $this->assertSame('active', $this->row('y.b')['status']);
    }

    /**
     * @param  string   $ownerType
     * @param  callable $declared
     * @return ScheduleSource
     */
    private function source(string $ownerType, callable $declared): ScheduleSource
    {
        return new class($ownerType, $declared) implements ScheduleSource {
            private $ownerType;
            private $declared;

            public function __construct(string $ownerType, callable $declared)
            {
                $this->ownerType = $ownerType;
                $this->declared = $declared;
            }

            public function ownerType(): string
            {
                return $this->ownerType;
            }

            public function declared(): array
            {
                return ($this->declared)();
            }
        };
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
     * @param  ScheduleSource[] $sources
     * @return ScheduleSync On the test's connection, with fire jobs on the test's lane
     */
    private function sync(array $sources = []): ScheduleSync
    {
        $config = new RuntimeConfig(['lanes' => [$this->fireLane]]);
        $store = new ScheduleStore($this->db);
        $schedules = new Schedules(
            $store,
            new ScheduleFireJobs(new PostgresJobQueue($this->db, $config), $this->fireLane),
            $config
        );

        return new ScheduleSync($this->db, $store, $schedules, $sources);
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
