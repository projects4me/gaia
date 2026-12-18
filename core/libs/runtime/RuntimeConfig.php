<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitResolver;

use Gaia\Libraries\Clock\MisfirePolicy;

/**
 * The durable runtime's limits, read from `config/runtime.php` (Runtime D-001, PP-013): the lanes a job can be queued
 * on, the lease, the claim batch, the concurrency caps by key prefix, the time budgets by kind, the retry settings,
 * with overrides by kind (Runtime D-003), the worker's shutdown grace and connection limit (Runtime D-004), and the
 * schedules' default misfire policy and fire_all cap (Clock D-002), and the graces of the overdue view (Clock D-003).
 * Values that are missing or not positive fall back to the defaults, so a bad environment variable never stops the
 * queue.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeConfig
{
    public const DEFAULT_LANES = ['dispatcher', 'internal', 'external', 'agent', 'bulk'];
    public const DEFAULT_RESERVED_LANES = ['interactive'];
    public const DEFAULT_LEASE_SECONDS = 60;
    public const DEFAULT_BATCH_SIZE = 10;
    public const DEFAULT_CONCURRENCY_CAP = 1;
    public const DEFAULT_TIME_BUDGET_SECONDS = 60;
    public const DEFAULT_SHUTDOWN_GRACE_SECONDS = 25;
    public const DEFAULT_WORKER_CONNECTIONS = 2;
    public const DEFAULT_HEARTBEAT_INTERVAL_SECONDS = 30;
    public const DEFAULT_HEARTBEAT_DEADLINE_SECONDS = 120;
    public const DEFAULT_OVERDUE_GRACE_SECONDS = 60;
    public const DEFAULT_TIMER_MAX_DAYS = 365;
    public const DEFAULT_LOOP_MAX_ITEMS = 1000;
    public const DEFAULT_LOOP_MAX_PARALLEL = 10;

    /**
     * The most items one loop step may run (Reliability doc §3): a configured value above it is capped.
     */
    public const LOOP_ITEMS_LIMIT = 10000;

    /**
     * A worker needs a control connection (LISTEN, claim, lease renewal, failure) and a work connection (the
     * handler's transaction), so it never opens fewer than this.
     */
    public const MIN_WORKER_CONNECTIONS = 2;

    /**
     * @var string[]
     */
    private $lanes;

    /**
     * @var string[]
     */
    private $reservedLanes;

    /**
     * @var int
     */
    private $leaseSeconds;

    /**
     * @var int
     */
    private $batchSize;

    /**
     * Cap by key prefix, longest prefix first.
     *
     * @var int[]
     */
    private $concurrencyCaps;

    /**
     * @var int
     */
    private $defaultConcurrencyCap;

    /**
     * @var int[]
     */
    private $timeBudgets;

    /**
     * @var int
     */
    private $defaultTimeBudgetSeconds;

    /**
     * @var int
     */
    private $shutdownGraceSeconds;

    /**
     * @var int
     */
    private $workerConnections;

    /**
     * @var int
     */
    private $heartbeatIntervalSeconds;

    /**
     * @var int
     */
    private $heartbeatDeadlineSeconds;

    /**
     * @var int
     */
    private $overdueTimerGraceSeconds;

    /**
     * @var int
     */
    private $overdueScheduleGraceSeconds;

    /**
     * @var int
     */
    private $overdueLeaseGraceSeconds;

    /**
     * @var int
     */
    private $timerMaxDays;

    /**
     * @var int
     */
    private $loopMaxItems;

    /**
     * @var int
     */
    private $loopMaxParallel;

    /**
     * @var string
     */
    private $misfirePolicy;

    /**
     * @var int
     */
    private $misfireFireAllMax;

    /**
     * The retry settings every kind starts from.
     *
     * @var RetrySettings
     */
    private $retry;

    /**
     * The retry settings each kind overrides, by kind.
     *
     * @var array[]
     */
    private $retryByKind;

    /**
     * The most a step may set its own retry policy to: maxAttempts, baseSeconds, maxBackoffSeconds.
     *
     * @var int[]
     */
    private $retryLimits;

    /**
     * The metrics store's base URL, without a trailing slash; empty when backpressure reads no web latency.
     *
     * @var string
     */
    private $metricsStoreUrl;

    /**
     * @param array $config The `runtime` entry of the settings (see config/runtime.php)
     */
    public function __construct(array $config = [])
    {
        $this->lanes = self::names($config['lanes'] ?? self::DEFAULT_LANES);
        $this->reservedLanes = self::names($config['reservedLanes'] ?? self::DEFAULT_RESERVED_LANES);
        $this->leaseSeconds = self::positive($config['leaseSeconds'] ?? null, self::DEFAULT_LEASE_SECONDS);
        $this->batchSize = self::positive($config['batchSize'] ?? null, self::DEFAULT_BATCH_SIZE);
        $this->defaultConcurrencyCap = self::positive(
            $config['defaultConcurrencyCap'] ?? null,
            self::DEFAULT_CONCURRENCY_CAP
        );
        $this->defaultTimeBudgetSeconds = self::positive(
            $config['defaultTimeBudgetSeconds'] ?? null,
            self::DEFAULT_TIME_BUDGET_SECONDS
        );
        $this->shutdownGraceSeconds = self::positive(
            $config['shutdownGraceSeconds'] ?? null,
            self::DEFAULT_SHUTDOWN_GRACE_SECONDS
        );
        $this->workerConnections = max(
            self::MIN_WORKER_CONNECTIONS,
            self::positive($config['workerConnections'] ?? null, self::DEFAULT_WORKER_CONNECTIONS)
        );
        $this->heartbeatIntervalSeconds = self::positive(
            $config['heartbeatIntervalSeconds'] ?? null,
            self::DEFAULT_HEARTBEAT_INTERVAL_SECONDS
        );
        // A deadline under two intervals would flag healthy workers between two beats
        $this->heartbeatDeadlineSeconds = max(
            2 * $this->heartbeatIntervalSeconds,
            self::positive($config['heartbeatDeadlineSeconds'] ?? null, self::DEFAULT_HEARTBEAT_DEADLINE_SECONDS)
        );
        $overdue = is_array($config['overdue'] ?? null) ? $config['overdue'] : [];
        $this->overdueTimerGraceSeconds = self::positive(
            $overdue['timerGraceSeconds'] ?? null,
            self::DEFAULT_OVERDUE_GRACE_SECONDS
        );
        $this->overdueScheduleGraceSeconds = self::positive(
            $overdue['scheduleGraceSeconds'] ?? null,
            self::DEFAULT_OVERDUE_GRACE_SECONDS
        );
        $this->overdueLeaseGraceSeconds = self::positive(
            $overdue['leaseGraceSeconds'] ?? null,
            self::DEFAULT_OVERDUE_GRACE_SECONDS
        );
        $timers = is_array($config['timers'] ?? null) ? $config['timers'] : [];
        $this->timerMaxDays = self::positive($timers['maxDays'] ?? null, self::DEFAULT_TIMER_MAX_DAYS);
        $loops = is_array($config['loops'] ?? null) ? $config['loops'] : [];
        $this->loopMaxItems = min(
            self::LOOP_ITEMS_LIMIT,
            self::positive($loops['maxItems'] ?? null, self::DEFAULT_LOOP_MAX_ITEMS)
        );
        $this->loopMaxParallel = self::positive($loops['maxParallel'] ?? null, self::DEFAULT_LOOP_MAX_PARALLEL);
        $schedules = is_array($config['schedules'] ?? null) ? $config['schedules'] : [];
        $policy = $schedules['misfirePolicy'] ?? null;
        $this->misfirePolicy = in_array($policy, MisfirePolicy::POLICIES, true) ? $policy : MisfirePolicy::FIRE_ONCE;
        $this->misfireFireAllMax = self::positive($schedules['fireAllMax'] ?? null, MisfirePolicy::DEFAULT_MAX);
        $this->concurrencyCaps = self::positiveMap($config['concurrencyCaps'] ?? []);
        uksort($this->concurrencyCaps, function ($a, $b) {
            return strlen((string) $b) - strlen((string) $a);
        });
        $this->timeBudgets = self::positiveMap($config['timeBudgets'] ?? []);
        $retry = is_array($config['retry'] ?? null) ? $config['retry'] : [];
        $this->retryByKind = array_filter(is_array($retry['byKind'] ?? null) ? $retry['byKind'] : [], 'is_array');
        unset($retry['byKind']);
        $limits = is_array($retry['limits'] ?? null) ? $retry['limits'] : [];
        unset($retry['limits']);
        $this->retryLimits = [
            'maxAttempts' => self::positive($limits['maxAttempts'] ?? null, RetrySettings::LIMIT_MAX_ATTEMPTS),
            'baseSeconds' => self::positive($limits['baseSeconds'] ?? null, RetrySettings::LIMIT_BASE_SECONDS),
            'maxBackoffSeconds' => self::positive($limits['maxBackoffSeconds'] ?? null, RetrySettings::LIMIT_MAX_BACKOFF_SECONDS),
        ];
        $this->retry = new RetrySettings($retry);
        $this->metricsStoreUrl = rtrim(trim((string) ($config['metricsStoreUrl'] ?? '')), '/');
    }

    /**
     * The configuration from the application settings.
     *
     * @return RuntimeConfig
     */
    public static function fromSettings(): RuntimeConfig
    {
        global $settings;
        $runtime = $settings->runtime ?? null;
        if (is_object($runtime) && method_exists($runtime, 'toArray')) {
            $runtime = $runtime->toArray();
        }

        return new self(RuntimeLimitValues::apply(is_array($runtime) ? $runtime : [], LimitResolver::fromConfig()));
    }

    /**
     * Whether jobs can be queued on this lane now: it is configured and not reserved for later.
     *
     * @param string $lane
     * @return bool
     */
    public function isOpenLane(string $lane): bool
    {
        return in_array($lane, $this->lanes, true) && !in_array($lane, $this->reservedLanes, true);
    }

    /**
     * @return string[]
     */
    public function lanes(): array
    {
        return $this->lanes;
    }

    /**
     * @return int
     */
    public function leaseSeconds(): int
    {
        return $this->leaseSeconds;
    }

    /**
     * @return int
     */
    public function batchSize(): int
    {
        return $this->batchSize;
    }

    /**
     * How many jobs of this concurrency key may be leased at once: the cap of the longest configured prefix the key
     * starts with, or the default cap.
     *
     * @param string $key
     * @return int
     */
    public function concurrencyCap(string $key): int
    {
        foreach ($this->concurrencyCaps as $prefix => $cap) {
            if (strpos($key, (string) $prefix) === 0) {
                return $cap;
            }
        }

        return $this->defaultConcurrencyCap;
    }

    /**
     * The caps by key prefix, longest prefix first.
     *
     * @return int[]
     */
    public function concurrencyCaps(): array
    {
        return $this->concurrencyCaps;
    }

    /**
     * @return int
     */
    public function defaultConcurrencyCap(): int
    {
        return $this->defaultConcurrencyCap;
    }

    /**
     * How long a job of this kind may run, in seconds.
     *
     * @param string $kind
     * @return int
     */
    public function timeBudgetSeconds(string $kind): int
    {
        return $this->timeBudgets[$kind] ?? $this->defaultTimeBudgetSeconds;
    }

    /**
     * How long a worker told to stop lets its current job finish before it gives the job back, in seconds.
     *
     * @return int
     */
    public function shutdownGraceSeconds(): int
    {
        return $this->shutdownGraceSeconds;
    }

    /**
     * How many database connections one worker process may open, never fewer than MIN_WORKER_CONNECTIONS.
     *
     * @return int
     */
    public function workerConnections(): int
    {
        return $this->workerConnections;
    }

    /**
     * The metrics store's base URL, where backpressure reads the web p95 (Reliability §4.3); empty when it is off.
     *
     * @return string
     */
    public function metricsStoreUrl(): string
    {
        return $this->metricsStoreUrl;
    }

    /**
     * The most often a worker writes its heartbeat, in seconds (Runtime D-010).
     *
     * @return int
     */
    public function heartbeatIntervalSeconds(): int
    {
        return $this->heartbeatIntervalSeconds;
    }

    /**
     * How long a worker may go without a heartbeat before the overdue view counts it as silent, in seconds. Only the
     * view reads it; the worker never checks itself.
     *
     * @return int
     */
    public function heartbeatDeadlineSeconds(): int
    {
        return $this->heartbeatDeadlineSeconds;
    }

    /**
     * How long after its dueAt an expected timer may still be unrun before the overdue view reports it, in seconds:
     * the queue adds it to dueAt to set the job's expectBy (Clock D-003).
     *
     * @return int
     */
    public function overdueTimerGraceSeconds(): int
    {
        return $this->overdueTimerGraceSeconds;
    }

    /**
     * How long after its nextDueAt an active schedule may still be unfired before the overdue view reports it, in
     * seconds (Clock D-003).
     *
     * @return int
     */
    public function overdueScheduleGraceSeconds(): int
    {
        return $this->overdueScheduleGraceSeconds;
    }

    /**
     * How long after its leaseExpiresAt a leased job may stay unreclaimed before the overdue view reports it, in
     * seconds (Clock D-003).
     *
     * @return int
     */
    public function overdueLeaseGraceSeconds(): int
    {
        return $this->overdueLeaseGraceSeconds;
    }

    /**
     * The longest a workflow's delay step may wait, in days: a longer duration is refused.
     *
     * @return int
     */
    public function timerMaxDays(): int
    {
        return $this->timerMaxDays;
    }

    /**
     * The most items one loop step may run (Workflows D-012); never above LOOP_ITEMS_LIMIT.
     *
     * @return int
     */
    public function loopMaxItems(): int
    {
        return $this->loopMaxItems;
    }

    /**
     * The most child runs one loop step keeps in flight in parallel mode (Workflows D-012).
     *
     * @return int
     */
    public function loopMaxParallel(): int
    {
        return $this->loopMaxParallel;
    }

    /**
     * The misfire policy of a schedule defined without one (Clock D-002); fire_once when the configured one is unknown.
     *
     * @return string
     */
    public function misfirePolicy(): string
    {
        return $this->misfirePolicy;
    }

    /**
     * The most missed slots one fire of a fire_all schedule runs; the rest stay due (Clock D-002).
     *
     * @return int
     */
    public function misfireFireAllMax(): int
    {
        return $this->misfireFireAllMax;
    }

    /**
     * How jobs of this kind are retried: the configured retry settings with the kind's overrides applied; an invalid
     * override falls back to the configured value.
     *
     * @param string $kind
     * @return RetrySettings
     */
    public function retry(string $kind): RetrySettings
    {
        return new RetrySettings($this->retryByKind[$kind] ?? [], $this->retry);
    }

    /**
     * The most a workflow step may set its own retry policy to (Reliability §3, PP-013): maxAttempts, baseSeconds and
     * maxBackoffSeconds.
     *
     * @return int[]
     */
    public function retryLimits(): array
    {
        return $this->retryLimits;
    }

    /**
     * @param mixed $names
     * @return string[]
     */
    private static function names($names): array
    {
        if (!is_array($names)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $names), function ($name) {
            return $name !== '';
        }));
    }

    /**
     * @param mixed $value
     * @param int $default
     * @return int
     */
    private static function positive($value, int $default): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $number === false ? $default : $number;
    }

    /**
     * The entries of a name => number map whose name is not empty and whose number is positive.
     *
     * @param mixed $map
     * @return int[]
     */
    private static function positiveMap($map): array
    {
        $positive = [];
        foreach (is_array($map) ? $map : [] as $name => $value) {
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ((string) $name !== '' && $number !== false) {
                $positive[(string) $name] = $number;
            }
        }

        return $positive;
    }
}
