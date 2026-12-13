<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\MisfirePolicy;
use Gaia\Libraries\Clock\ScheduleFireJobs;
use Gaia\Libraries\Clock\ScheduleFiring;
use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Clock\ScheduleStore;
use Gaia\Libraries\Runtime\Handlers\ScheduleFireHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Noop;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for Schedules and ScheduleFiring on the test database (Clock D-001, D-002): an active schedule
 * always has exactly one live schedule.fire job, through activation, firing (run by a worker's drain), pause, resume
 * and expression changes. Times are in 2030, so the fire jobs Schedules queues are not due; a test makes one due by
 * moving its dueAt, as the clock reaching the slot would, and sets the time ScheduleFiring sees. Each test uses lanes of
 * its own and deletes its jobs and schedules afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SchedulesTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $control;

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $work;

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $app;

    /**
     * @var string
     */
    private $fireLane;

    /**
     * @var string
     */
    private $workLane;

    /**
     * @var string
     */
    private $prefix;

    /**
     * @var \DateTimeImmutable What both Schedules and ScheduleFiring take as now
     */
    private $now;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->control = $di->get('db');
        $this->work = $di->get('db');
        $this->app = $di->get('db');
        $suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->fireLane = 'sf' . $suffix;
        $this->workLane = 'sw' . $suffix;
        $this->prefix = 'test.' . $suffix . '.';
        $this->now = self::at('2030-01-01 00:00:30');
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ([$this->control, $this->work, $this->app] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        $this->app->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane IN (?, ?))',
            [$this->fireLane, $this->workLane]
        );
        $this->app->execute('DELETE FROM jobs WHERE lane IN (?, ?)', [$this->fireLane, $this->workLane]);
        $this->app->execute('DELETE FROM schedules WHERE name LIKE ?', [$this->prefix . '%']);
        foreach ([$this->control, $this->work, $this->app] as $db) {
            $db->close();
        }
    }

    /**
     * A new schedule is active, due at its first occurrence after now, with exactly one live fire job for that slot
     * on the internal lane's stand-in, keyed by schedule and slot.
     *
     * @return void
     */
    public function testActivationQueuesExactlyOneLiveFireJob()
    {
        $id = $this->define('a', ['intervalSeconds' => 60]);

        $row = $this->schedule($id);
        $this->assertSame('active', $row['status']);
        $this->assertSame('2030-01-01 00:01:00', $row['nextDueAt']);
        $this->assertSame(MisfirePolicy::FIRE_ONCE, $row['misfirePolicy'], 'the configured default');
        $jobs = $this->liveFireJobs($id);
        $this->assertCount(1, $jobs);
        $this->assertSame('schedule:' . $id . ':2030-01-01T00:01:00Z', $jobs[0]['idempotencyKey']);
        $this->assertSame('2030-01-01 00:01:00', $jobs[0]['dueAt']);
        $this->assertSame(['scheduleId' => $id, 'slot' => '2030-01-01T00:01:00Z'], json_decode($jobs[0]['payload'], true));

        $this->inTransaction(function (Schedules $schedules) {
            $schedules->activate($this->prefix . 'a');
        });
        $this->assertCount(1, $this->liveFireJobs($id), 'activating an active schedule changes nothing');
    }

    /**
     * Defining a schedule again with the same timing keeps its fire job; a new expression, or timezone, replaces it.
     *
     * @return void
     */
    public function testChangingTheExpressionReplacesTheFireJob()
    {
        $id = $this->define('b', ['expression' => '*/5 * * * *']);
        $first = $this->liveFireJobs($id)[0]['id'];

        $this->define('b', ['expression' => '*/5 * * * *', 'payload' => ['changed' => true]]);
        $this->assertSame([$first], array_column($this->liveFireJobs($id), 'id'));

        $this->define('b', ['expression' => '0 * * * *']);
        $jobs = $this->liveFireJobs($id);
        $this->assertCount(1, $jobs);
        $this->assertNotSame($first, $jobs[0]['id']);
        $this->assertSame('2030-01-01 01:00:00', $this->schedule($id)['nextDueAt']);
        $this->assertSame('cancelled', $this->job($first)['status']);

        $this->define('b', ['expression' => '0 * * * *', 'timezone' => 'Asia/Kolkata']);
        $this->assertCount(1, $this->liveFireJobs($id));
        $this->assertSame('2030-01-01 00:30:00', $this->schedule($id)['nextDueAt'], 'on the hour in +05:30');
    }

    /**
     * Pause cancels the fire job and clears nextDueAt; activate resumes from the first occurrence after then, with a
     * new fire job; disable cancels it again. A paused schedule redefined with new timing stays paused.
     *
     * @return void
     */
    public function testPauseCancelsAndActivateResumes()
    {
        $id = $this->define('c', ['intervalSeconds' => 60]);
        $first = $this->liveFireJobs($id)[0]['id'];

        $this->inTransaction(function (Schedules $schedules) {
            $schedules->pause($this->prefix . 'c');
        });
        $this->assertSame([], $this->liveFireJobs($id));
        $this->assertSame('cancelled', $this->job($first)['status']);
        $this->assertSame(['paused', null], [$this->schedule($id)['status'], $this->schedule($id)['nextDueAt']]);

        $this->define('c', ['intervalSeconds' => 120]);
        $this->assertSame([], $this->liveFireJobs($id));
        $this->assertSame('paused', $this->schedule($id)['status']);

        $this->now = self::at('2030-01-01 00:10:30');
        $this->inTransaction(function (Schedules $schedules) {
            $schedules->activate($this->prefix . 'c');
        });
        $this->assertSame('2030-01-01 00:12:00', $this->schedule($id)['nextDueAt']);
        $this->assertCount(1, $this->liveFireJobs($id));

        $this->inTransaction(function (Schedules $schedules) {
            $schedules->disable($this->prefix . 'c');
        });
        $this->assertSame([], $this->liveFireJobs($id));
        $this->assertSame('disabled', $this->schedule($id)['status']);
    }

    /**
     * Firing queues the work job for the slot and the next fire job, and moves nextDueAt, all committed with the fire
     * job: the schedule keeps exactly one live fire job.
     *
     * @return void
     */
    public function testFiringQueuesTheWorkAndTheNextFireJob()
    {
        $id = $this->define('d', ['intervalSeconds' => 60, 'payload' => ['scope' => 'all']]);
        $fired = $this->makeDue($id);
        $this->now = self::at('2030-01-01 00:01:05');

        $this->assertSame(1, $this->worker()->drain([$this->fireLane]));

        $this->assertSame('succeeded', $this->job($fired)['status']);
        $work = $this->workJobs();
        $this->assertCount(1, $work);
        $this->assertSame('test.work', $work[0]['kind']);
        $this->assertSame($this->prefix . 'd:2030-01-01T00:01:00Z', $work[0]['idempotencyKey']);
        $this->assertSame(['scope' => 'all', 'slot' => '2030-01-01T00:01:00Z'], json_decode($work[0]['payload'], true));
        $this->assertSame('2030-01-01 00:02:00', $this->schedule($id)['nextDueAt']);
        $jobs = $this->liveFireJobs($id);
        $this->assertCount(1, $jobs);
        $this->assertSame('2030-01-01 00:02:00', $jobs[0]['dueAt']);
    }

    /**
     * A fire that fails after its writes leaves neither the work job nor the next fire job: nextDueAt stays and the
     * fire job is queued again for its retry, still the one live fire job.
     *
     * @return void
     */
    public function testAFailedFireLeavesNeitherJob()
    {
        $id = $this->define('e', ['intervalSeconds' => 60]);
        $fired = $this->makeDue($id);
        $this->now = self::at('2030-01-01 00:01:05');
        $real = $this->handler();
        $failing = new class ($real) implements JobHandler {
            /**
             * @var JobHandler
             */
            private $real;

            /**
             * @param JobHandler $real
             */
            public function __construct(JobHandler $real)
            {
                $this->real = $real;
            }

            /**
             * {@inheritdoc}
             */
            public function kind(): string
            {
                return ScheduleFireJobs::KIND;
            }

            /**
             * {@inheritdoc}
             */
            public function handle(Job $job, JobContext $context): void
            {
                $this->real->handle($job, $context);
                throw new \RuntimeException('forced failure after the fire');
            }
        };

        $this->worker($failing)->drain([$this->fireLane]);

        $this->assertSame([], $this->workJobs());
        $this->assertSame('2030-01-01 00:01:00', $this->schedule($id)['nextDueAt']);
        $this->assertSame([$fired], array_column($this->liveFireJobs($id), 'id'));
        $this->assertSame('queued', $this->job($fired)['status']);
    }

    /**
     * A second fire of a slot already fired, or of a paused schedule, does nothing and succeeds.
     *
     * @return void
     */
    public function testARepeatedFireIsIdempotent()
    {
        $id = $this->define('f', ['intervalSeconds' => 60]);
        $this->makeDue($id);
        $this->now = self::at('2030-01-01 00:01:05');
        $this->worker()->drain([$this->fireLane]);
        $next = $this->liveFireJobs($id)[0]['id'];

        $again = $this->enqueueFire($id, '2030-01-01T00:01:00Z');
        $this->assertSame(1, $this->worker()->drain([$this->fireLane]));

        $this->assertSame('succeeded', $this->job($again)['status']);
        $this->assertCount(1, $this->workJobs());
        $this->assertSame('2030-01-01 00:02:00', $this->schedule($id)['nextDueAt']);
        $this->assertSame([$next], array_column($this->liveFireJobs($id), 'id'));

        $this->inTransaction(function (Schedules $schedules) {
            $schedules->pause($this->prefix . 'f');
        });
        $paused = $this->enqueueFire($id, '2030-01-01T00:02:00Z');
        $this->worker()->drain([$this->fireLane]);
        $this->assertSame('succeeded', $this->job($paused)['status']);
        $this->assertCount(1, $this->workJobs());
        $this->assertSame([], $this->liveFireJobs($id));
    }

    /**
     * After an outage (the 00:01 fire runs at 00:05:30), each misfire policy runs what it says and moves on.
     *
     * @dataProvider misfires
     * @param string   $policy
     * @param string[] $run  The slots whose work is queued
     * @param string   $next The next nextDueAt
     * @return void
     */
    public function testEachMisfirePolicyAfterAnOutage(string $policy, array $run, string $next)
    {
        $id = $this->define('g', ['intervalSeconds' => 60, 'misfirePolicy' => $policy]);
        $this->makeDue($id);
        $this->now = self::at('2030-01-01 00:05:30');

        $this->worker(null, ['schedules' => ['fireAllMax' => 3]])->drain([$this->fireLane]);

        $slots = array_map(function ($job) {
            return json_decode($job['payload'], true)['slot'];
        }, $this->workJobs());
        sort($slots);
        $this->assertSame($run, $slots);
        $this->assertSame($next, $this->schedule($id)['nextDueAt']);
        $jobs = $this->liveFireJobs($id);
        $this->assertCount(1, $jobs);
        $this->assertSame($next, $jobs[0]['dueAt']);
    }

    /**
     * @return array[]
     */
    public static function misfires(): array
    {
        return [
            'fire_once' => [MisfirePolicy::FIRE_ONCE, ['2030-01-01T00:01:00Z'], '2030-01-01 00:06:00'],
            'fire_all, capped' => [
                MisfirePolicy::FIRE_ALL,
                ['2030-01-01T00:01:00Z', '2030-01-01T00:02:00Z', '2030-01-01T00:03:00Z'],
                '2030-01-01 00:04:00',
            ],
            'skip' => [MisfirePolicy::SKIP, [], '2030-01-01 00:06:00'],
        ];
    }

    /**
     * Schedules only works inside the caller's transaction, and refuses a name it does not know.
     *
     * @return void
     */
    public function testSchedulesNeedsATransactionAndAKnownName()
    {
        try {
            $this->schedules()->pause($this->prefix . 'none');
            $this->fail('pause ran outside a transaction');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->inTransaction(function (Schedules $schedules) {
            $schedules->activate($this->prefix . 'none');
        });
    }

    /**
     * @param string $name Suffix of the schedule's name
     * @param array  $definition
     * @return string The schedule's id
     */
    private function define(string $name, array $definition): string
    {
        return $this->inTransaction(function (Schedules $schedules) use ($name, $definition) {
            return $schedules->upsert($definition + [
                'name' => $this->prefix . $name,
                'ownerType' => 'system',
                'jobKind' => 'test.work',
                'lane' => $this->workLane,
            ]);
        });
    }

    /**
     * @param callable $call Given Schedules on the app connection
     * @return mixed What the call returned
     */
    private function inTransaction(callable $call)
    {
        $this->app->begin();
        try {
            $result = $call($this->schedules());
            $this->app->commit();
        } catch (\Throwable $e) {
            $this->app->rollback();
            throw $e;
        }

        return $result;
    }

    /**
     * @return Schedules
     */
    private function schedules(): Schedules
    {
        $config = $this->config();

        return new Schedules(
            new ScheduleStore($this->app),
            new ScheduleFireJobs(new PostgresJobQueue($this->app, $config), $this->fireLane),
            $config,
            function () {
                return $this->now;
            }
        );
    }

    /**
     * The schedule's fire job made due now, as the clock reaching its slot would.
     *
     * @param string $id
     * @return string The fire job's id
     */
    private function makeDue(string $id): string
    {
        $job = $this->liveFireJobs($id)[0]['id'];
        $this->app->execute(
            'UPDATE jobs SET "dueAt" = (now() AT TIME ZONE \'UTC\') - interval \'1 second\' WHERE id = ?',
            [$job]
        );

        return $job;
    }

    /**
     * A fire job for a slot, due now, as a duplicate delivery would be.
     *
     * @param string $id
     * @param string $slot
     * @return string The job's id
     */
    private function enqueueFire(string $id, string $slot): string
    {
        $this->app->begin();
        $job = (new PostgresJobQueue($this->app, $this->config()))->enqueue(new NewJob(
            $this->fireLane,
            ScheduleFireJobs::KIND,
            ['scheduleId' => $id, 'slot' => $slot],
            ['idempotencyKey' => 'schedule:' . $id . ':' . $slot]
        ));
        $this->app->commit();

        return $job['id'];
    }

    /**
     * @param array $config
     * @return RuntimeConfig
     */
    private function config(array $config = []): RuntimeConfig
    {
        return new RuntimeConfig($config + ['lanes' => [$this->fireLane, $this->workLane]]);
    }

    /**
     * @param RuntimeConfig|null $config
     * @return ScheduleFireHandler On the work connection, seeing the test's now
     */
    private function handler(?RuntimeConfig $config = null): ScheduleFireHandler
    {
        $config = $config ?? $this->config();
        $jobs = new PostgresJobQueue($this->work, $config);

        return new ScheduleFireHandler(new ScheduleFiring(
            new ScheduleStore($this->work),
            new ScheduleFireJobs($jobs, $this->fireLane),
            $jobs,
            $config,
            function () {
                return $this->now;
            }
        ));
    }

    /**
     * @param JobHandler|null $handler The schedule.fire handler; the real one when null
     * @param array           $config
     * @return Worker
     */
    private function worker(?JobHandler $handler = null, array $config = []): Worker
    {
        $config = $this->config($config + ['retry' => ['baseSeconds' => 3600]]);
        $longestBackoff = new JobFailurePolicy($config, function (int $max) {
            return $max;
        });

        return new Worker(
            new PostgresJobQueue($this->control, $config, $longestBackoff),
            new PostgresJobQueue($this->work, $config, $longestBackoff),
            $this->work,
            new JobNotifications($this->control),
            new JobHandlers([$handler ?? $this->handler($config)]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, $longestBackoff),
            new Logger('test', ['noop' => new Noop()]),
            'test-worker'
        );
    }

    /**
     * @param string $id
     * @return array[] The schedule's live fire jobs
     */
    private function liveFireJobs(string $id): array
    {
        return $this->app->fetchAll(
            'SELECT * FROM jobs WHERE kind = ? AND lane = ? AND "idempotencyKey" LIKE ?'
            . ' AND status IN (\'queued\', \'leased\') ORDER BY "dueAt"',
            Enum::FETCH_ASSOC,
            [ScheduleFireJobs::KIND, $this->fireLane, 'schedule:' . $id . ':%']
        );
    }

    /**
     * @return array[] The work jobs queued on the work lane
     */
    private function workJobs(): array
    {
        return $this->app->fetchAll(
            'SELECT * FROM jobs WHERE lane = ? ORDER BY "dueAt"',
            Enum::FETCH_ASSOC,
            [$this->workLane]
        );
    }

    /**
     * @param string $id
     * @return array
     */
    private function schedule(string $id): array
    {
        return $this->app->fetchOne('SELECT * FROM schedules WHERE id = ?', Enum::FETCH_ASSOC, [$id]);
    }

    /**
     * @param string $id
     * @return array
     */
    private function job(string $id): array
    {
        return $this->app->fetchOne('SELECT * FROM jobs WHERE id = ?', Enum::FETCH_ASSOC, [$id]);
    }

    /**
     * @param string $time UTC
     * @return \DateTimeImmutable
     */
    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
