<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Clock\ScheduleSync;
use Phalcon\Db\Adapter\AdapterInterface;
use Gaia\Libraries\Telemetry\JobSpan;
use Gaia\Libraries\Telemetry\Tracing;
use Phalcon\Logger\LoggerInterface;

/**
 * Runs the jobs of its lanes (PP-002, PP-005; Runtime D-004). A worker never wakes itself: it claims what is due when
 * it starts, then sleeps on LISTEN p4m_jobs (a lane has new work) and p4m_clock (time passed) and claims when told.
 * It waits on the notifications with a short timeout only to see a stop request.
 *
 * Each job runs inside a transaction on the work connection: the handler's writes and the job's completion commit
 * together. A failure rolls them back and goes to JobQueue::fail, which retries or makes the job dead by its error
 * class (JobFailurePolicy). A kind without a handler is dead at once. Claims, lease renewals, failures and releases go
 * through the control connection, outside the handler's transaction. What the handler asked to do after the commit
 * (JobContext::afterCommit) runs once the job has committed, failing open; what it asked to do after a failure
 * (JobContext::afterFailure) runs once the failed attempt is rolled back and recorded, failing open too.
 *
 * On a clock notification the worker first reaps expired leases (LeaseReaper, Runtime D-006): many workers hear the
 * tick, and the reaper's advisory lock lets one of them reap. A reap that changed something logs one line. Then it takes
 * the stuck work on again (a ClockRecovery, e.g. the workflow runs stuck in running, Runtime D-008).
 *
 * Told to stop, the worker claims nothing more, lets the running job finish within the grace period, gives back that
 * job (when the grace ran out) and the claimed jobs it did not start, and returns.
 *
 * A worker started with a WorkerRegistry registers when `run` starts, reports in after each claim loop (throttled by the
 * registry) and records a graceful stop (Runtime D-010). It only reports; it never checks itself or the others. `drain`
 * does not register. A registry call that fails is logged and left: the jobs do not depend on it.
 *
 * The dispatcher lane has no jobs of its own: woken for it, the worker hands batches of outbox rows and integration
 * inbox rows to the dispatcher (OutboxDispatcher, InboxDispatcher) until none is left (Runtime D-005, Workflows D-016).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Worker
{
    /**
     * The channel clock-gaia notifies when time passed (PP-005); any payload.
     */
    public const CLOCK_CHANNEL = 'p4m_clock';

    /**
     * How long one wait for a notification lasts, in milliseconds, before the worker looks for a stop request. It
     * never claims on a timeout.
     */
    public const WAIT_MS = 1000;

    /**
     * How many reaped job ids the reap log line lists at most.
     */
    public const REAP_LOG_IDS = 20;

    /**
     * The lane whose caps halve while the core is under pressure.
     */
    public const EXTERNAL_LANE = 'external';

    /**
     * The share of each key's cap the external lane keeps under pressure.
     */
    public const PRESSURED_CAP_FACTOR = 0.5;

    /**
     * @var JobQueue The queue on the control connection
     */
    private $control;

    /**
     * @var JobQueue The queue on the work connection, where jobs succeed in the handler's transaction
     */
    private $work;

    /**
     * @var AdapterInterface The work connection
     */
    private $workDb;

    /**
     * @var JobNotifications
     */
    private $notifications;

    /**
     * @var JobHandlers
     */
    private $handlers;

    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @var WorkerSignals
     */
    private $signals;

    /**
     * @var LeaseReaper
     */
    private $reaper;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var string
     */
    private $name;

    /**
     * @var DispatchSource|null
     */
    private $dispatcher;

    /**
     * @var ClockRecovery|null
     */
    private $recovery;

    /**
     * @var WorkerRegistry|null
     */
    private $registry;

    /**
     * @var ScheduleSync|null
     */
    private $scheduleSync;

    /**
     * @var StartupTask[]
     */
    private $startupTasks;

    /**
     * @var JobSpan
     */
    private $jobSpan;

    /**
     * @var CorePressure|null
     */
    private $pressure;

    /**
     * @var bool Whether the last logged state was under pressure
     */
    private $pressured = false;

    /**
     * @param JobQueue $control The queue on the control connection
     * @param JobQueue $work The queue on the work connection
     * @param AdapterInterface $workDb The work connection
     * @param JobNotifications $notifications Listening on the control connection
     * @param JobHandlers $handlers
     * @param RuntimeConfig $config
     * @param WorkerSignals $signals
     * @param LeaseReaper $reaper On the control connection
     * @param LoggerInterface $logger
     * @param string $name The lease owner, e.g. host:pid
     * @param DispatchSource|null $dispatcher Runs the dispatcher lane (the outbox and the integration inbox); that lane runs its jobs like any other when null
     * @param ClockRecovery|null $recovery Takes stuck work on again on clock ticks, after the reap; none when null
     * @param WorkerRegistry|null $registry Where `run` registers and reports in; none when null
     * @param ScheduleSync|null $scheduleSync Syncs the system and workflow schedules when `run` starts; none when null
     * @param StartupTask[] $startupTasks Run once when `run` starts, after the schedule sync
     * @param JobSpan|null $jobSpan Records a span per job attempt; none (tracing off) when null
     * @param CorePressure|null $pressure Judges whether the core is under pressure; none (never pressured) when null
     */
    public function __construct(
        JobQueue $control,
        JobQueue $work,
        AdapterInterface $workDb,
        JobNotifications $notifications,
        JobHandlers $handlers,
        RuntimeConfig $config,
        WorkerSignals $signals,
        LeaseReaper $reaper,
        LoggerInterface $logger,
        string $name,
        ?DispatchSource $dispatcher = null,
        ?ClockRecovery $recovery = null,
        ?WorkerRegistry $registry = null,
        ?ScheduleSync $scheduleSync = null,
        array $startupTasks = [],
        ?JobSpan $jobSpan = null,
        ?CorePressure $pressure = null
    ) {
        $this->pressure = $pressure;
        $this->control = $control;
        $this->work = $work;
        $this->workDb = $workDb;
        $this->notifications = $notifications;
        $this->handlers = $handlers;
        $this->config = $config;
        $this->signals = $signals;
        $this->reaper = $reaper;
        $this->logger = $logger;
        $this->name = $name;
        $this->dispatcher = $dispatcher;
        $this->recovery = $recovery;
        $this->registry = $registry;
        $this->scheduleSync = $scheduleSync;
        $this->startupTasks = $startupTasks;
        $this->jobSpan = $jobSpan ?? new JobSpan(Tracing::disabled());
    }

    /**
     * Run until told to stop: claim everything due in the lanes, then claim a lane again each time it is notified, and
     * reap expired leases then claim every lane on a clock notification.
     *
     * @param string[] $lanes
     * @return void
     */
    public function run(array $lanes): void
    {
        $lanes = $this->requireLanes($lanes);
        $this->notifications->listen([PostgresJobQueue::CHANNEL, self::CLOCK_CHANNEL]);
        $this->logger->info('worker started', ['worker' => $this->name, 'lanes' => implode(',', $lanes)]);
        $this->report('register', function () use ($lanes) {
            $this->registry->register((string) gethostname(), (int) getmypid(), $lanes);
        });

        $this->syncSchedules();
        $this->runStartupTasks();

        $due = $lanes;
        while (!$this->signals->stopRequested()) {
            foreach ($due as $lane) {
                $this->runLane($lane);
            }
            $this->report('heartbeat', function () {
                $this->registry->beat();
            });
            $due = $this->signals->stopRequested() ? [] : $this->woken($lanes);
            if ($due === null) {
                $this->reapLeases();
                $this->recoverRuns();
                $due = $lanes;
            }
        }

        $this->report('stop', function () {
            $this->registry->stop();
        });
        $this->logger->info('worker stopped', ['worker' => $this->name]);
    }

    /**
     * Make the system and workflow schedules match their sources, failing open: a sync that fails is logged and the
     * worker goes on, the next worker start tries again.
     *
     * @return void
     */
    private function syncSchedules(): void
    {
        if ($this->scheduleSync === null) {
            return;
        }
        try {
            $this->scheduleSync->syncAll();
        } catch (\Throwable $error) {
            $this->logger->warning('schedule sync failed', ['worker' => $this->name, 'error' => $error->getMessage()]);
        }
    }

    /**
     * Run each startup task, failing open: a task that fails is logged and the worker goes on, the next worker start
     * tries again.
     *
     * @return void
     */
    private function runStartupTasks(): void
    {
        foreach ($this->startupTasks as $task) {
            try {
                $task->run();
            } catch (\Throwable $error) {
                $this->logger->warning('startup task failed', [
                    'worker' => $this->name,
                    'task' => $task->name(),
                    'error' => $error->getMessage(),
                ]);
            }
        }
    }

    /**
     * Tell the registry something, failing open: a registry that cannot be written is logged and the worker goes on.
     *
     * @param string $what register, heartbeat or stop
     * @param callable $call
     * @return void
     */
    private function report(string $what, callable $call): void
    {
        if ($this->registry === null) {
            return;
        }
        try {
            $call();
        } catch (\Throwable $error) {
            $this->logger->warning('worker ' . $what . ' failed', ['worker' => $this->name, 'error' => $error->getMessage()]);
        }
    }

    /**
     * Run every job of the lanes that is due now, then return; for tests and api-tester cases, which need async work
     * done before they look. A job retried for later is not due now, so this ends.
     *
     * @param string[] $lanes
     * @return int How many jobs were run
     */
    public function drain(array $lanes): int
    {
        $lanes = $this->requireLanes($lanes);
        $ran = 0;
        do {
            $round = 0;
            foreach ($lanes as $lane) {
                if (!$this->signals->stopRequested()) {
                    $round += $this->runLane($lane);
                }
            }
            $ran += $round;
        } while ($round > 0 && !$this->signals->stopRequested());

        return $ran;
    }

    /**
     * Claim and run batches of the lane until it has nothing due or a stop was asked.
     *
     * @param string $lane
     * @return int How many jobs were run
     */
    private function runLane(string $lane): int
    {
        if ($lane === OutboxWriter::DISPATCHER && $this->dispatcher !== null) {
            return $this->runDispatcher();
        }
        $ran = 0;
        while (!$this->signals->stopRequested()) {
            $pressured = $this->underPressure();
            if ($this->pausesBulk() && $lane === PostgresJobQueue::BULK_LANE) {
                // The core always wins: bulk work waits until the pressure passes (the next clock tick claims it).
                break;
            }
            $factor = $pressured && $lane === self::EXTERNAL_LANE ? self::PRESSURED_CAP_FACTOR : 1.0;
            $jobs = $this->control->claim($lane, $this->name, null, $factor);
            if ($jobs === []) {
                break;
            }
            foreach ($jobs as $index => $row) {
                if ($this->signals->stopRequested()) {
                    $this->releaseAll(array_slice($jobs, $index));
                    break;
                }
                try {
                    $this->runJob(new Job($row));
                } catch (\Throwable $error) {
                    // The job's outcome could not be recorded: give back the rest of the batch before the worker dies.
                    $this->releaseQuietly(array_slice($jobs, $index + 1));
                    throw $error;
                }
                $ran++;
            }
        }

        return $ran;
    }

    /**
     * Whether the last sampled state pauses the bulk lane: any reason but the queue ceiling. The ceiling only
     * refuses new bulk jobs; pausing the lane that drains them would keep the queue above it.
     *
     * @return bool
     */
    private function pausesBulk(): bool
    {
        if ($this->pressure === null) {
            return false;
        }
        $reasons = array_keys($this->pressure->state()->reasons());

        return array_diff($reasons, [PressureState::REASON_QUEUE_CEILING]) !== [];
    }

    /**
     * Whether the core is under pressure now (Reliability §4.3), logging each change of state once.
     *
     * @return bool
     */
    private function underPressure(): bool
    {
        if ($this->pressure === null) {
            return false;
        }
        $state = $this->pressure->state();
        $pressured = $state->isUnderPressure();
        if ($pressured !== $this->pressured) {
            $this->pressured = $pressured;
            $this->logger->warning(
                $pressured ? 'backpressure on' : 'backpressure off',
                ['worker' => $this->name, 'level' => $state->level(), 'reasons' => implode('; ', $state->reasons())]
            );
        }

        return $pressured;
    }

    /**
     * Dispatch outbox rows in batches until a batch dispatches none or the worker is told to stop.
     *
     * @return int The number of rows dispatched
     */
    private function runDispatcher(): int
    {
        $ran = 0;
        while (!$this->signals->stopRequested()) {
            $dispatched = $this->dispatcher->dispatchBatch($this->config->batchSize());
            if ($dispatched === 0) {
                break;
            }
            $ran += $dispatched;
        }

        return $ran;
    }

    /**
     * Wait for notifications and say which lanes to claim: the lanes notified on p4m_jobs, or null for a tick on
     * p4m_clock, after which the worker reaps expired leases and claims every lane.
     *
     * @param string[] $lanes
     * @return string[]|null
     */
    private function woken(array $lanes): ?array
    {
        $due = [];
        foreach ($this->notifications->wait(self::WAIT_MS) as $notification) {
            if ($notification['channel'] === self::CLOCK_CHANNEL) {
                return null;
            }
            if ($notification['channel'] === PostgresJobQueue::CHANNEL && in_array($notification['payload'], $lanes, true)) {
                $due[$notification['payload']] = true;
            }
        }

        return array_values(array_intersect($lanes, array_keys($due)));
    }

    /**
     * Reap expired leases, logging one 'job lease expired' line per lease and one summary line when that changed
     * something. A reap that fails is logged and left to the next tick: the worker's own jobs do not depend on it.
     *
     * @return void
     */
    private function reapLeases(): void
    {
        try {
            $reaped = $this->reaper->reap();
        } catch (\Throwable $error) {
            $this->logger->warning('lease reap failed', ['worker' => $this->name, 'error' => $error->getMessage()]);
            return;
        }
        if ($reaped === []) {
            return;
        }
        foreach ($reaped as $row) {
            $this->logger->warning('job lease expired', [
                'worker' => $this->name,
                'job_id' => $row['id'],
                'lane' => $row['lane'],
                'kind' => $row['kind'],
                'outcome' => $row['status'],
            ]);
        }
        $statuses = array_count_values(array_column($reaped, 'status'));
        $ids = array_column($reaped, 'id');
        $this->logger->warning('leases reaped', [
            'worker' => $this->name,
            'count' => count($reaped),
            'queued' => $statuses[JobFailure::QUEUED] ?? 0,
            'dead' => $statuses[JobFailure::DEAD] ?? 0,
            'job_ids' => implode(',', array_slice($ids, 0, self::REAP_LOG_IDS))
                . (count($ids) > self::REAP_LOG_IDS ? ',+' . (count($ids) - self::REAP_LOG_IDS) . ' more' : ''),
        ]);
    }

    /**
     * Take the stuck work on again, logging one line when there was any. A recovery that fails is logged and left to
     * the next tick.
     *
     * @return void
     */
    private function recoverRuns(): void
    {
        if ($this->recovery === null) {
            return;
        }
        try {
            $recovered = $this->recovery->recover();
        } catch (\Throwable $error) {
            $this->logger->warning('run recovery failed', ['worker' => $this->name, 'error' => $error->getMessage()]);
            return;
        }
        if ($recovered === []) {
            return;
        }
        $this->logger->warning('stuck runs recovered', [
            'worker' => $this->name,
            'count' => count($recovered),
            'statuses' => json_encode(array_count_values(array_column($recovered, 'status'))),
            'run_ids' => implode(',', array_slice(array_column($recovered, 'id'), 0, self::REAP_LOG_IDS)),
        ]);
    }

    /**
     * Run one claimed job and record how it ended.
     *
     * @param Job $job
     * @return void
     */
    private function runJob(Job $job): void
    {
        $this->jobSpan->begin($job->id(), $job->lane(), $job->kind(), $job->attempt(), $job->traceparent());
        try {
            $this->attempt($job);
        } finally {
            $this->jobSpan->end();
        }
    }

    /**
     * Run one attempt of a job in its own transaction and record its outcome.
     *
     * @param Job $job
     * @return void
     */
    private function attempt(Job $job): void
    {
        $startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $started = microtime(true);
        $this->logger->info('job started', $this->logContext($job, ['attempt' => $job->attempt()]));

        $handler = $this->handlers->forKind($job->kind());
        if ($handler === null) {
            $this->failJob($job, $startedAt, $started, new NonRetryableJobError(
                "No handler runs the job kind '{$job->kind()}': add a {$this->handlerHint($job->kind())} in "
                . 'core/libs/runtime/handlers/.'
            ));
            return;
        }

        $committed = null;
        $context = null;
        try {
            $this->workDb->begin();
            $this->signals->startJob($job->kind(), $this->config->timeBudgetSeconds($job->kind()));
            $context = new JobContext($this->control, $job->id(), $this->name);
            $handler->handle($job, $context);
            $this->signals->finishJob();
            if (!$this->workDb->isUnderTransaction()) {
                throw new NonRetryableJobError(
                    "The handler of '{$job->kind()}' ended the job's transaction: handlers must not commit or roll back."
                );
            }
            if (!$this->work->succeed($job->id(), $this->name, $startedAt)) {
                $this->rollback();
                $this->finished($job, $started, 'lost', 'The worker no longer held the job; its writes were rolled back.');
                return;
            }
            $this->workDb->commit();
            $committed = $context;
            $this->finished($job, $started, 'succeeded');
        } catch (WorkerStopping $stopping) {
            $this->signals->abandonJob();
            $this->rollback();
            $released = $this->control->release($job->id(), $this->name);
            $this->finished($job, $started, $released ? 'released' : 'lost', $stopping->getMessage());
        } catch (JobDeferred $deferred) {
            $this->signals->abandonJob();
            $this->rollback();
            $this->defer($job, $startedAt, $started, $deferred);
        } catch (\Throwable $error) {
            $this->signals->abandonJob();
            $this->rollback();
            $failure = $this->failJob($job, $startedAt, $started, $error);
            if ($failure !== null && $context !== null) {
                $this->afterFailure($job, $context, $failure);
            }
        }
        if ($committed !== null) {
            $this->afterCommit($job, $committed);
        }
    }

    /**
     * Hold the deferred job's key, then give the job back without counting the attempt (Integrations D-009). The hold
     * comes first, so no worker claims the job again before it. A hold that cannot be written is recorded as the
     * attempt's failure, which the runtime retries with backoff, rather than releasing a job nothing holds.
     *
     * @param Job $job
     * @param \DateTimeImmutable $startedAt
     * @param float $started
     * @param JobDeferred $deferred
     * @return void
     */
    private function defer(Job $job, \DateTimeImmutable $startedAt, float $started, JobDeferred $deferred): void
    {
        try {
            $this->control->holdKey($deferred->key(), $deferred->until(), $deferred->reason());
        } catch (\Throwable $error) {
            $this->failJob($job, $startedAt, $started, $error);
            return;
        }
        $released = $this->control->release($job->id(), $this->name);
        $this->finished($job, $started, $released ? 'deferred' : 'lost', $deferred->getMessage());
    }

    /**
     * Run what the handler asked to do once its job committed. Each callback fails open: an error is logged and the
     * next one still runs.
     *
     * @param Job $job
     * @param JobContext $context
     * @return void
     */
    private function afterCommit(Job $job, JobContext $context): void
    {
        foreach ($context->committedCallbacks() as $callback) {
            try {
                $callback();
            } catch (\Throwable $error) {
                $this->logger->error('job after-commit failed', $this->logContext($job, ['error' => $error->getMessage()]));
            }
        }
    }

    /**
     * Run what the handler asked to do once its failed attempt was rolled back and recorded. Each callback fails open:
     * an error is logged, rolled back when it left a transaction open, and the next one still runs.
     *
     * @param Job $job
     * @param JobContext $context
     * @param JobFailure $failure
     * @return void
     */
    private function afterFailure(Job $job, JobContext $context, JobFailure $failure): void
    {
        foreach ($context->failureCallbacks() as $callback) {
            try {
                $callback($failure);
            } catch (\Throwable $error) {
                $this->rollback();
                $this->logger->error('job after-failure failed', $this->logContext($job, ['error' => $error->getMessage()]));
            }
        }
    }

    /**
     * @param Job $job
     * @param \DateTimeImmutable $startedAt
     * @param float $started
     * @param \Throwable $error
     * @return JobFailure|null How the attempt was recorded; null when the worker no longer held the job
     */
    private function failJob(Job $job, \DateTimeImmutable $startedAt, float $started, \Throwable $error): ?JobFailure
    {
        $failure = $this->control->fail($job->id(), $this->name, $startedAt, $error);
        if ($failure === null) {
            $this->finished($job, $started, 'lost', $error->getMessage());
            return null;
        }
        $this->finished($job, $started, $failure->status(), $failure->error(), [
            'error_class' => $failure->errorClass(),
            'retry_at' => $failure->dueAt() === null ? null : $failure->dueAt()->format(\DATE_ATOM),
        ]);

        return $failure;
    }

    /**
     * Give back claimed jobs the worker will not run.
     *
     * @param array[] $rows
     * @return void
     */
    private function releaseAll(array $rows): void
    {
        foreach ($rows as $row) {
            $job = new Job($row);
            $this->control->release($job->id(), $this->name);
            $this->logger->info('job released', $this->logContext($job, ['outcome' => 'released']));
        }
    }

    /**
     * Roll the handler's transaction back, if one is still open.
     *
     * @return void
     */
    private function rollback(): void
    {
        try {
            if ($this->workDb->isUnderTransaction()) {
                $this->workDb->rollback();
            }
        } catch (\Throwable $error) {
            // Record the job's outcome on the control connection even when the work connection is broken.
            $this->logger->warning('job rollback failed', ['worker' => $this->name, 'error' => $error->getMessage()]);
        }
    }

    /**
     * Give back claimed jobs on the way out of an error, without hiding that error.
     *
     * @param array[] $rows
     * @return void
     */
    private function releaseQuietly(array $rows): void
    {
        try {
            $this->releaseAll($rows);
        } catch (\Throwable $error) {
            $this->logger->warning('job release failed', ['worker' => $this->name, 'error' => $error->getMessage()]);
        }
    }

    /**
     * @param Job $job
     * @param float $started
     * @param string $outcome succeeded, queued (to retry), dead, released, deferred or lost
     * @param string|null $error
     * @param array $extra
     * @return void
     */
    private function finished(Job $job, float $started, string $outcome, ?string $error = null, array $extra = []): void
    {
        $this->jobSpan->outcome($outcome);
        $context = $this->logContext($job, [
            'outcome' => $outcome,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ] + array_filter($extra + ['error' => $error], function ($value) {
            return $value !== null;
        }));
        if (in_array($outcome, ['succeeded', 'released', 'deferred'], true)) {
            $this->logger->info('job finished', $context);
        } else {
            $this->logger->warning('job finished', $context);
        }
    }

    /**
     * @param Job $job
     * @param array $extra
     * @return array job_id, lane, kind, worker and, when the job has one, trace_id
     */
    private function logContext(Job $job, array $extra = []): array
    {
        $context = ['job_id' => $job->id(), 'lane' => $job->lane(), 'kind' => $job->kind(), 'worker' => $this->name];
        $traceId = $job->traceId();
        if ($traceId !== null) {
            $context['trace_id'] = $traceId;
        }

        return $context + $extra;
    }

    /**
     * @param string $kind
     * @return string A handler file name for the kind, e.g. IntegrationPollHandler.php
     */
    private function handlerHint(string $kind): string
    {
        return str_replace(' ', '', ucwords(preg_replace('/[^a-zA-Z0-9]+/', ' ', $kind))) . 'Handler.php';
    }

    /**
     * @param string[] $lanes
     * @return string[]
     * @throws \InvalidArgumentException When there is no lane, or one is not open
     */
    private function requireLanes(array $lanes): array
    {
        $lanes = array_values(array_unique($lanes));
        if ($lanes === []) {
            throw new \InvalidArgumentException('A worker needs at least one lane.');
        }
        foreach ($lanes as $lane) {
            if (!$this->config->isOpenLane($lane)) {
                throw new \InvalidArgumentException("The worker cannot run the lane '{$lane}': it is not open.");
            }
        }

        return $lanes;
    }
}
