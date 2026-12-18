<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\CorePressure;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobDeferred;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\OutboxDispatcher;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\PressureState;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerRegistry;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Runtime\WorkerStopping;
use Gaia\Libraries\Telemetry\JsonLogFormatter;
use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\LogScope;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;
use Gaia\Tests\Libraries\Runtime\Fixtures\Handlers\RecordingTestHandler;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for Worker on the test database, with the fixture handlers (test.record runs the callback each test
 * sets). Each test uses a lane of its own and deletes its jobs afterwards. The worker gets its own control and work
 * connections; a third connection plays the rest of Gaia queuing jobs.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerTest extends TestCase
{
    private const TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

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
    private $lane;

    /**
     * @var string
     */
    private $logFile;

    /**
     * @var WorkerSignals
     */
    private $signals;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->control = $di->get('db');
        $this->work = $di->get('db');
        $this->app = $di->get('db');
        $this->lane = 'tw' . substr(md5(uniqid('', true)), 0, 12);
        $this->logFile = tempnam(sys_get_temp_dir(), 'worker-log');
        $this->signals = new WorkerSignals(25);
        RecordingTestHandler::$callback = null;
        $this->app->execute('CREATE TABLE IF NOT EXISTS worker_test_writes (lane varchar(20), note varchar(50))');
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        RecordingTestHandler::$callback = null;
        foreach ([$this->control, $this->work, $this->app] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        $this->app->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane = ?)',
            [$this->lane]
        );
        $this->app->execute('DELETE FROM jobs WHERE lane = ?', [$this->lane]);
        $this->app->execute('DELETE FROM runtime_keys WHERE "key" = ?', ['worker-test:' . $this->lane]);
        $this->app->execute('DROP TABLE IF EXISTS worker_test_writes');
        foreach ([$this->control, $this->work, $this->app] as $db) {
            $db->close();
        }
        @unlink($this->logFile);
    }

    /**
     * drain runs a queued job: the handler's write and the job's success commit together, and the start and finish
     * are logged with the job's id, lane, kind and trace id.
     *
     * @return void
     */
    public function testDrainRunsAQueuedJob()
    {
        RecordingTestHandler::$callback = function (Job $job) {
            $this->assertSame(['note' => 'hello'], $job->payload());
            $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'hello']);
        };
        $id = $this->enqueue(['payload' => ['note' => 'hello'], 'traceparent' => self::TRACEPARENT]);

        $this->assertSame(1, $this->worker()->drain([$this->lane]));

        $job = $this->job($id);
        $this->assertSame('succeeded', $job['status']);
        $this->assertSame(1, $this->writes());
        $this->assertSame(1, (int) $this->app->fetchColumn(
            'SELECT COUNT(*) FROM job_attempts WHERE "jobId" = ? AND outcome = \'succeeded\'',
            [$id]
        ));

        $logs = $this->logs();
        $this->assertSame(['job started', 'job finished'], array_column($logs, 'msg'));
        foreach ($logs as $entry) {
            $this->assertSame($id, $entry['job_id']);
            $this->assertSame($this->lane, $entry['lane']);
            $this->assertSame('test.record', $entry['kind']);
            $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $entry['trace_id']);
        }
        $this->assertSame('succeeded', $logs[1]['outcome']);
        $this->assertSame(0, $this->worker()->drain([$this->lane]), 'the due queue is empty');
    }

    /**
     * drain runs every due job of the lane, past one batch, and leaves jobs due later.
     *
     * @return void
     */
    public function testDrainEmptiesTheDueQueueOnly()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->enqueue();
        }
        $later = $this->enqueue(['dueAt' => new \DateTimeImmutable('+1 hour')]);

        $this->assertSame(5, $this->worker(['batchSize' => 2])->drain([$this->lane]));

        $this->assertSame(5, (int) $this->app->fetchColumn(
            'SELECT COUNT(*) FROM jobs WHERE lane = ? AND status = \'succeeded\'',
            [$this->lane]
        ));
        $this->assertSame('queued', $this->job($later)['status']);
    }

    /**
     * A kind without a handler is dead at once, with an error that says how to add one.
     *
     * @return void
     */
    public function testAnUnknownKindIsDead()
    {
        $id = $this->enqueue(['kind' => 'integration.poll']);

        $this->worker()->drain([$this->lane]);

        $job = $this->job($id);
        $this->assertSame('dead', $job['status']);
        $this->assertSame(
            "No handler runs the job kind 'integration.poll': add a IntegrationPollHandler.php in "
            . 'core/libs/runtime/handlers/.',
            $job['lastError']
        );
    }

    /**
     * A failing handler's writes are rolled back and the failure goes through JobFailurePolicy: retryable is queued
     * again, not retryable is dead.
     *
     * @return void
     */
    public function testAFailureRollsBackAndGoesThroughThePolicy()
    {
        $retry = $this->enqueue(['payload' => ['fail' => 'retry']]);
        $dead = $this->enqueue(['payload' => ['fail' => 'dead']]);
        RecordingTestHandler::$callback = function (Job $job) {
            $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'x']);
            if ($job->payload()['fail'] === 'dead') {
                throw new NonRetryableJobError('Bad mapping');
            }
            throw new \RuntimeException('Connection reset');
        };

        $this->worker(['retry' => ['baseSeconds' => 3600]])->drain([$this->lane]);

        $this->assertSame(0, $this->writes());
        $this->assertSame('queued', $this->job($retry)['status']);
        $this->assertStringContainsString('Connection reset', $this->job($retry)['lastError']);
        $this->assertSame('dead', $this->job($dead)['status']);
        $this->assertSame('Bad mapping', $this->job($dead)['lastError']);
    }

    /**
     * A handler that throws JobDeferred gives its job back (Integrations D-009): the attempt's writes roll back, the
     * key is held until the deferral's time, the job is queued again with its attempt not counted, and the finish is
     * logged as deferred at info.
     *
     * @return void
     */
    public function testADeferredJobHoldsItsKeyAndIsReleasedUncounted()
    {
        $key = 'worker-test:' . $this->lane;
        $until = new \DateTimeImmutable('+10 minutes');
        RecordingTestHandler::$callback = function () use ($key, $until) {
            $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'x']);
            throw new JobDeferred($key, $until, 'circuit_open');
        };
        $id = $this->enqueue(['concurrencyKey' => $key]);

        $this->worker()->drain([$this->lane]);

        $this->assertSame(0, $this->writes());
        $job = $this->job($id);
        $this->assertSame('queued', $job['status']);
        $this->assertSame(0, (int) $job['attempts'], 'a deferral is not an attempt');
        $hold = $this->app->fetchOne(
            'SELECT "heldUntil", reason FROM runtime_keys WHERE "key" = ?',
            Enum::FETCH_ASSOC,
            [$key]
        );
        $this->assertSame('circuit_open', $hold['reason']);
        $this->assertSame($until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), substr($hold['heldUntil'], 0, 19));
        $finished = array_values(array_filter($this->logs(), function ($entry) {
            return $entry['msg'] === 'job finished';
        }));
        $this->assertSame('deferred', $finished[0]['outcome']);
        $this->assertSame('info', $finished[0]['level']);
    }

    /**
     * A deferral whose hold cannot be written is the attempt's failure, retried with backoff, never a release that
     * nothing holds.
     *
     * @return void
     */
    public function testADeferralWhoseHoldFailsIsAFailedAttempt()
    {
        RecordingTestHandler::$callback = function () {
            throw new JobDeferred('worker-test:' . $this->lane, new \DateTimeImmutable('+10 minutes'), str_repeat('x', 300));
        };
        $id = $this->enqueue(['concurrencyKey' => 'worker-test:' . $this->lane]);

        $this->worker(['retry' => ['baseSeconds' => 3600]])->drain([$this->lane]);

        $job = $this->job($id);
        $this->assertSame('queued', $job['status']);
        $this->assertSame(1, (int) $job['attempts']);
        $this->assertStringContainsString('reason of at most', (string) $job['lastError']);
        $this->assertFalse($this->app->fetchOne(
            'SELECT 1 FROM runtime_keys WHERE "key" = ? AND "heldUntil" IS NOT NULL',
            Enum::FETCH_ASSOC,
            ['worker-test:' . $this->lane]
        ));
    }

    /**
     * A failed attempt runs the handler's afterFailure callbacks once it is rolled back and recorded: on the work
     * connection outside a transaction (so their writes stay), with the JobFailure (retried, then dead). A callback that
     * throws is logged and the next one still runs; a job that succeeds runs none.
     *
     * @return void
     */
    public function testAFailedAttemptRunsTheAfterFailureCallbacksAfterTheRollback()
    {
        $retry = $this->enqueue(['payload' => ['fail' => 'retry']]);
        $dead = $this->enqueue(['payload' => ['fail' => 'dead']]);
        $ok = $this->enqueue(['payload' => ['fail' => 'no']]);
        $seen = [];
        RecordingTestHandler::$callback = function (Job $job, JobContext $context) use (&$seen) {
            $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'rolled']);
            $context->afterFailure(function () {
                throw new \RuntimeException('Recorder down');
            });
            $context->afterFailure(function (JobFailure $failure) use (&$seen, $job) {
                $this->assertFalse($this->work->isUnderTransaction());
                $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'kept']);
                $seen[$job->payload()['fail']] = [$failure->status(), $failure->errorClass()];
            });
            if ($job->payload()['fail'] === 'dead') {
                throw new NonRetryableJobError('Bad mapping');
            }
            if ($job->payload()['fail'] === 'retry') {
                throw new \RuntimeException('Connection reset');
            }
        };

        $this->worker(['retry' => ['baseSeconds' => 3600]])->drain([$this->lane]);

        $this->assertSame(['retry' => ['queued', 'retryable'], 'dead' => ['dead', 'non_retryable']], $seen);
        $this->assertSame('succeeded', $this->job($ok)['status']);
        $this->assertSame(['kept', 'kept', 'rolled'], array_map('strval', array_column($this->app->fetchAll(
            'SELECT note FROM worker_test_writes WHERE lane = ? ORDER BY note',
            Enum::FETCH_ASSOC,
            [$this->lane]
        ), 'note')));
        $this->assertSame(2, count(array_filter($this->logs(), function ($entry) {
            return $entry['msg'] === 'job after-failure failed' && $entry['error'] === 'Recorder down';
        })));
        $this->assertSame('queued', $this->job($retry)['status']);
        $this->assertSame('dead', $this->job($dead)['status']);
    }

    /**
     * A handler that ends the job's transaction itself makes the job dead instead of letting it succeed.
     *
     * @return void
     */
    public function testAHandlerThatEndsTheTransactionIsDead()
    {
        $id = $this->enqueue();
        RecordingTestHandler::$callback = function () {
            $this->work->commit();
        };

        $this->worker()->drain([$this->lane]);

        $this->assertSame('dead', $this->job($id)['status']);
        $this->assertStringContainsString('must not commit or roll back', $this->job($id)['lastError']);
    }

    /**
     * A job past its kind's time budget is rolled back and retried.
     *
     * @return void
     */
    public function testAJobPastItsTimeBudgetFails()
    {
        $id = $this->enqueue();
        RecordingTestHandler::$callback = function () {
            $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'slow']);
            $until = microtime(true) + 2.5;
            while (microtime(true) < $until) {
                usleep(50000);
            }
        };

        $this->worker(['timeBudgets' => ['test.record' => 1], 'retry' => ['baseSeconds' => 3600]])
            ->drain([$this->lane]);

        $job = $this->job($id);
        $this->assertSame('queued', $job['status']);
        $this->assertStringContainsString("1 s time budget of the kind 'test.record'", $job['lastError']);
        $this->assertSame(0, $this->writes());
    }

    /**
     * JobContext::renewLease extends the lease at once, outside the handler's transaction.
     *
     * @return void
     */
    public function testRenewLeaseExtendsTheLease()
    {
        $id = $this->enqueue();
        RecordingTestHandler::$callback = function (Job $job, JobContext $context) {
            $this->app->execute('UPDATE jobs SET "leaseExpiresAt" = "leaseExpiresAt" - interval \'50 seconds\' WHERE id = ?', [$job->id()]);
            $this->assertTrue($context->renewLease());
            $seconds = (float) $this->app->fetchColumn(
                'SELECT EXTRACT(EPOCH FROM ("leaseExpiresAt" - (now() AT TIME ZONE \'UTC\'))) FROM jobs WHERE id = ?',
                [$job->id()]
            );
            $this->assertGreaterThan(55, $seconds);
        };

        $this->worker()->drain([$this->lane]);

        $this->assertSame('succeeded', $this->job($id)['status']);
    }

    /**
     * Told to stop during a job, the worker lets that job finish and gives back the claimed jobs it did not start.
     *
     * @return void
     */
    public function testAStopLetsTheJobFinishAndReleasesTheRest()
    {
        $first = $this->enqueue(['priority' => 1]);
        $second = $this->enqueue(['priority' => 2]);
        RecordingTestHandler::$callback = function () {
            $this->signals->requestStop();
        };

        $this->assertSame(1, $this->worker()->drain([$this->lane]));

        $this->assertSame('succeeded', $this->job($first)['status']);
        $released = $this->job($second);
        $this->assertSame('queued', $released['status']);
        $this->assertSame(0, (int) $released['attempts']);
        $this->assertNull($released['leaseOwner']);
    }

    /**
     * A job interrupted when the grace period ran out is rolled back and given back, not failed.
     *
     * @return void
     */
    public function testAJobPastTheGracePeriodIsReleased()
    {
        $id = $this->enqueue();
        RecordingTestHandler::$callback = function () {
            $this->work->execute('INSERT INTO worker_test_writes (lane, note) VALUES (?, ?)', [$this->lane, 'cut']);
            $this->signals->requestStop();
            throw new WorkerStopping(25);
        };

        $this->worker()->drain([$this->lane]);

        $job = $this->job($id);
        $this->assertSame('queued', $job['status']);
        $this->assertSame(0, (int) $job['attempts']);
        $this->assertNull($job['lastError']);
        $this->assertSame(0, $this->writes());
        $this->assertSame(0, (int) $this->app->fetchColumn('SELECT COUNT(*) FROM job_attempts WHERE "jobId" = ?', [$id]));
    }

    /**
     * run claims what is due when it starts, then sleeps on LISTEN until a job is queued and runs it at once; it stops
     * when asked.
     *
     * @return void
     */
    public function testRunIsWokenByNotify()
    {
        $this->enqueue(['payload' => ['n' => 1]]);
        $ran = [];
        RecordingTestHandler::$callback = function (Job $job) use (&$ran) {
            $ran[] = [$job->payload()['n'], microtime(true)];
            if (count($ran) === 2) {
                $this->signals->requestStop();
            }
        };
        $queuedAt = null;
        $notifications = new class ($this->control, function () use (&$queuedAt) {
            if ($queuedAt === null) {
                $this->enqueue(['payload' => ['n' => 2]]);
                $queuedAt = microtime(true);
            }
        }) extends JobNotifications {
            /**
             * @var callable
             */
            private $beforeWait;

            /**
             * @param \Phalcon\Db\Adapter\AdapterInterface $db
             * @param callable $beforeWait
             */
            public function __construct($db, callable $beforeWait)
            {
                parent::__construct($db);
                $this->beforeWait = $beforeWait;
            }

            /**
             * {@inheritdoc}
             */
            public function wait(int $timeoutMs): array
            {
                ($this->beforeWait)();

                return parent::wait($timeoutMs);
            }
        };

        $this->worker([], $notifications)->run([$this->lane]);

        $this->assertSame([1, 2], array_column($ran, 0));
        $this->assertLessThan(1.0, $ran[1][1] - $queuedAt, 'the queued job ran within a second');
    }

    /**
     * run registers the worker, reports in after its claim loops (throttled by the registry) and records the stop when
     * told to stop; drain does not register.
     *
     * @return void
     */
    public function testRunRegistersHeartbeatsAndRecordsTheStop()
    {
        $registry = new WorkerRegistry($this->control, 30);
        $drained = new WorkerRegistry($this->control, 30);
        try {
            $this->enqueue();
            RecordingTestHandler::$callback = function () {
                $this->signals->requestStop();
            };

            $this->worker([], null, null, null, $drained)->drain([$this->lane]);
            $this->assertFalse($this->workerRow($drained), 'drain does not register');

            $this->worker([], null, null, null, $registry)->run([$this->lane]);

            $row = $this->workerRow($registry);
            $this->assertSame($this->lane, $row['lanes']);
            $this->assertSame(getmypid(), (int) $row['pid']);
            $this->assertNotNull($row['stoppedAt']);
        } finally {
            $this->app->execute('DELETE FROM workers WHERE id IN (?, ?)', [$registry->id(), $drained->id()]);
        }
    }

    /**
     * A registry that cannot write is logged and the worker still runs its job.
     *
     * @return void
     */
    public function testAFailingRegistryDoesNotStopTheWorker()
    {
        $broken = new class ($this->control, 30) extends WorkerRegistry {
            /**
             * {@inheritdoc}
             */
            public function register(string $host, int $pid, array $lanes): void
            {
                throw new \RuntimeException('no table');
            }
        };
        $id = $this->enqueue();
        RecordingTestHandler::$callback = function () {
            $this->signals->requestStop();
        };

        $this->worker([], null, null, null, $broken)->run([$this->lane]);

        $this->assertSame('succeeded', $this->job($id)['status']);
        $messages = array_column($this->logs(), 'msg');
        $this->assertContains('worker register failed', $messages);
    }

    /**
     * @param WorkerRegistry $registry
     * @return array|false
     */
    private function workerRow(WorkerRegistry $registry)
    {
        return $this->app->fetchOne('SELECT * FROM workers WHERE id = ?', Enum::FETCH_ASSOC, [$registry->id()]);
    }

    /**
     * A worker that died left its job leased: on the next clock tick, after the lease expired, the reaper gives the job
     * back (one log line names it) and the woken worker runs it. Without a tick nothing is reaped.
     *
     * @return void
     */
    public function testAClockTickReapsAnExpiredLeaseAndAnotherWorkerRunsTheJob()
    {
        $id = $this->enqueue(['payload' => ['n' => 1]]);
        $queue = new PostgresJobQueue($this->app, $this->config());
        $this->assertSame([$id], array_column($queue->claim($this->lane, 'dead-worker'), 'id'));
        $this->app->execute(
            'UPDATE jobs SET "leaseExpiresAt" = (now() AT TIME ZONE \'UTC\') - interval \'1 second\' WHERE id = ?',
            [$id]
        );
        $ran = [];
        RecordingTestHandler::$callback = function (Job $job) use (&$ran) {
            $ran[] = $job->attempt();
            $this->signals->requestStop();
        };
        $ticks = [
            [['channel' => 'p4m_jobs', 'payload' => 'other-lane']],
            [['channel' => Worker::CLOCK_CHANNEL, 'payload' => 'clock-gaia']],
        ];
        $notifications = new class ($this->control, $ticks, $this->signals) extends JobNotifications {
            /**
             * @var array[]
             */
            private $ticks;

            /**
             * @var WorkerSignals
             */
            private $signals;

            /**
             * @param \Phalcon\Db\Adapter\AdapterInterface $db
             * @param array[] $ticks What each wait returns, in order
             * @param WorkerSignals $signals
             */
            public function __construct($db, array $ticks, WorkerSignals $signals)
            {
                parent::__construct($db);
                $this->ticks = $ticks;
                $this->signals = $signals;
            }

            /**
             * {@inheritdoc}
             */
            public function wait(int $timeoutMs): array
            {
                if ($this->ticks === []) {
                    $this->signals->requestStop();
                    return [];
                }

                return array_shift($this->ticks);
            }
        };

        $this->worker([], $notifications)->run([$this->lane]);

        $this->assertSame([2], $ran, 'the job ran once more, as its second attempt');
        $this->assertSame('succeeded', $this->job($id)['status']);
        $outcomes = $this->app->fetchAll(
            'SELECT outcome FROM job_attempts WHERE "jobId" = ? ORDER BY attempt',
            Enum::FETCH_ASSOC,
            [$id]
        );
        $this->assertSame(['lease_expired', 'succeeded'], array_column($outcomes, 'outcome'));
        $reaps = array_values(array_filter($this->logs(), function ($entry) {
            return $entry['msg'] === 'leases reaped';
        }));
        $this->assertCount(1, $reaps);
        $this->assertStringContainsString($id, $reaps[0]['job_ids']);
        $this->assertGreaterThanOrEqual(1, $reaps[0]['queued']);
        $expired = array_values(array_filter($this->logs(), function ($entry) use ($id) {
            return $entry['msg'] === 'job lease expired' && $entry['job_id'] === $id;
        }));
        $this->assertCount(1, $expired);
        $this->assertSame($this->lane, $expired[0]['lane']);
        $this->assertSame('test.record', $expired[0]['kind']);
        $this->assertSame('queued', $expired[0]['outcome']);
    }

    /**
     * A reap that fails on a clock tick is logged and the worker still claims every lane.
     *
     * @return void
     */
    public function testAFailedReapIsLoggedAndTheWorkerStillClaims()
    {
        $ran = 0;
        RecordingTestHandler::$callback = function () use (&$ran) {
            $ran++;
            $this->signals->requestStop();
        };
        $reaper = new class extends LeaseReaper {
            public function __construct()
            {
            }

            public function reap(): array
            {
                throw new \RuntimeException('reaper down');
            }
        };
        $notifications = new class ($this->control, function () {
            $this->enqueue();
        }) extends JobNotifications {
            /**
             * @var callable
             */
            private $beforeTick;

            /**
             * @param \Phalcon\Db\Adapter\AdapterInterface $db
             * @param callable $beforeTick Queues the job the tick should get claimed
             */
            public function __construct($db, callable $beforeTick)
            {
                parent::__construct($db);
                $this->beforeTick = $beforeTick;
            }

            /**
             * {@inheritdoc}
             */
            public function wait(int $timeoutMs): array
            {
                ($this->beforeTick)();

                return [['channel' => Worker::CLOCK_CHANNEL, 'payload' => 'clock-gaia']];
            }
        };

        $this->worker([], $notifications, null, $reaper)->run([$this->lane]);

        $this->assertSame(1, $ran, 'the job queued before the tick ran');
        $failures = array_values(array_filter($this->logs(), function ($entry) {
            return $entry['msg'] === 'lease reap failed';
        }));
        $this->assertCount(1, $failures);
        $this->assertSame('reaper down', $failures[0]['error']);
    }

    /**
     * A lane that is not open is refused.
     *
     * @return void
     */
    public function testRefusesALaneThatIsNotOpen()
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->worker()->drain(['interactive']);
    }

    /**
     * The dispatcher lane hands batches of the configured size to the outbox dispatcher until one dispatches nothing.
     *
     * @return void
     */
    public function testTheDispatcherLaneRunsTheOutboxDispatcher()
    {
        $dispatcher = new class extends OutboxDispatcher {
            public $batches = [];
            private $results = [3, 2, 0];

            public function __construct()
            {
            }

            public function dispatchBatch(int $batch): int
            {
                $this->batches[] = $batch;

                return array_shift($this->results) ?? 0;
            }
        };

        $ran = $this->worker(['lanes' => ['dispatcher', $this->lane], 'batchSize' => 4], null, $dispatcher)
            ->drain(['dispatcher']);

        $this->assertSame(5, $ran);
        // drain's second round finds nothing left.
        $this->assertSame([4, 4, 4, 4], $dispatcher->batches);
    }

    /**
     * Under pressure the bulk lane is not claimed and the external lane is claimed with half its caps; any other lane,
     * and every lane while the core is normal, is claimed as usual. One log line per change of state.
     *
     * @return void
     */
    public function testPressurePausesBulkAndHalvesExternal()
    {
        $claims = [];
        $control = $this->createMock(JobQueue::class);
        $control->method('claim')->willReturnCallback(function ($lane, $worker, $batch = null, $factor = 1.0) use (&$claims) {
            $claims[] = [$lane, $factor];

            return [];
        });
        $state = new PressureState();
        $pressure = $this->createMock(CorePressure::class);
        $pressure->method('state')->willReturnCallback(function () use (&$state) {
            return $state;
        });
        $config = new RuntimeConfig(['lanes' => ['bulk', 'external', 'internal', 'interactive'], 'reservedLanes' => ['interactive']]);
        $worker = new Worker(
            $control,
            new PostgresJobQueue($this->work, $config),
            $this->work,
            new JobNotifications($this->control),
            JobHandlers::fromDirectory(__DIR__ . '/fixtures/handlers', 'Gaia\\Tests\\Libraries\\Runtime\\Fixtures\\Handlers'),
            $config,
            $this->signals,
            new LeaseReaper($this->control, $config),
            new Logger('test', ['local' => $this->logAdapter()]),
            'test-worker',
            null,
            null,
            null,
            null,
            [],
            null,
            $pressure
        );

        $worker->drain(['bulk', 'external', 'internal']);
        $this->assertSame([['bulk', 1.0], ['external', 1.0], ['internal', 1.0]], $claims);

        $claims = [];
        $state = new PressureState([PressureState::REASON_DB_POOL => 'database connections 9 of 10, at or above 90 %']);
        $worker->drain(['bulk', 'external', 'internal']);
        $worker->drain(['bulk']);
        $this->assertSame([['external', 0.5], ['internal', 1.0]], $claims);

        $claims = [];
        $state = new PressureState([PressureState::REASON_QUEUE_CEILING => '10 queued jobs, at or above the ceiling of 10']);
        $worker->drain(['bulk', 'external']);
        $this->assertSame([['bulk', 1.0], ['external', 0.5]], $claims);

        $claims = [];
        $state = new PressureState();
        $worker->drain(['bulk', 'external']);
        $this->assertSame([['bulk', 1.0], ['external', 1.0]], $claims);
        $worker->drain(['bulk']);
        $messages = array_column($this->logs(), 'msg');
        $this->assertSame(['backpressure on', 'backpressure off'], array_values(array_filter($messages, function ($m) {
            return strpos($m, 'backpressure') === 0;
        })));
    }

    /**
     * @param array $config
     * @param JobNotifications|null $notifications
     * @param OutboxDispatcher|null $dispatcher
     * @param LeaseReaper|null $reaper
     * @return Worker
     */
    private function worker(
        array $config = [],
        ?JobNotifications $notifications = null,
        ?OutboxDispatcher $dispatcher = null,
        ?LeaseReaper $reaper = null,
        ?WorkerRegistry $registry = null
    ): Worker {
        $config = $this->config($config);
        $logger = new Logger('test', ['local' => $this->logAdapter()]);

        return new Worker(
            new PostgresJobQueue($this->control, $config),
            new PostgresJobQueue($this->work, $config),
            $this->work,
            $notifications ?? new JobNotifications($this->control),
            JobHandlers::fromDirectory(__DIR__ . '/fixtures/handlers', 'Gaia\\Tests\\Libraries\\Runtime\\Fixtures\\Handlers'),
            $config,
            $this->signals,
            $reaper ?? new LeaseReaper($this->control, $config, new JobFailurePolicy($config, function () {
                return 0;
            })),
            $logger,
            'test-worker',
            $dispatcher,
            null,
            $registry
        );
    }

    /**
     * @param array $config
     * @return RuntimeConfig
     */
    private function config(array $config = []): RuntimeConfig
    {
        return new RuntimeConfig($config + ['lanes' => [$this->lane, 'interactive'], 'reservedLanes' => ['interactive']]);
    }

    /**
     * @return StreamAdapter
     */
    private function logAdapter(): StreamAdapter
    {
        $adapter = new StreamAdapter($this->logFile);
        $adapter->setFormatter(new JsonLogFormatter(
            'gaia-cli',
            'application',
            new LogRedactor(SecureFieldCatalog::fromNames([])),
            new LogScope()
        ));

        return $adapter;
    }

    /**
     * @return array[] The log entries written so far
     */
    private function logs(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->logFile)));

        return array_values(array_map(function ($line) {
            return json_decode($line, true);
        }, $lines));
    }

    /**
     * Queue a test.record job on the test's lane, committed on the third connection.
     *
     * @param array $values kind, payload (array), and the NewJob options priority, dueAt, traceparent
     * @return string The job's id
     */
    private function enqueue(array $values = []): string
    {
        $queue = new PostgresJobQueue($this->app, $this->config());
        $this->app->begin();
        $options = array_intersect_key($values, array_flip(['priority', 'dueAt', 'traceparent', 'concurrencyKey']));
        $row = $queue->enqueue(new NewJob(
            $this->lane,
            $values['kind'] ?? 'test.record',
            $values['payload'] ?? [],
            $options
        ));
        $this->app->commit();

        return $row['id'];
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
     * @return int How many rows the handlers wrote and committed on the test's lane
     */
    private function writes(): int
    {
        return (int) $this->app->fetchColumn('SELECT COUNT(*) FROM worker_test_writes WHERE lane = ?', [$this->lane]);
    }
}
