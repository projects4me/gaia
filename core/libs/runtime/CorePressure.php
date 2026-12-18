<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Telemetry\ProtectionLog;
use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Judges whether the core is under pressure, for one worker (Reliability §4.3). At most every 30 s it samples three
 * signals and compares them with the system limits:
 * - the web p95 (slowest route, from the metrics store) against backpressure.webP95Ms: pressure only once it has
 *   stayed above the target for 2 minutes of samples; a sample at or below it, no sample, or a gap of more than two
 *   sample intervals since the last sample (the worker did not ask) starts over;
 * - the database client connections in use against max_connections × backpressure.dbPoolPercent %: pressure when
 *   they reach it;
 * - the queued jobs against queue.ceiling: the ceiling when they reach it.
 * A signal or limit that cannot be read counts as normal (fail open). Between samples it returns the last state.
 * Sampling blocks the caller: up to the gateway's 2 s timeout plus two short database reads, every 30 s.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CorePressure
{
    public const SAMPLE_SECONDS = 30;

    /**
     * How long the web p95 must stay above its target before it counts as pressure.
     */
    public const SUSTAIN_SECONDS = 120;

    /**
     * @var MetricsStoreGateway
     */
    private $metrics;

    /**
     * @var CoreLoadReader
     */
    private $load;

    /**
     * @var LimitResolver
     */
    private $limits;

    /**
     * Monotonic seconds.
     *
     * @var callable(): float
     */
    private $clock;

    /**
     * @var float|null When the last sample was taken
     */
    private $sampledAt;

    /**
     * @var float|null When the web p95 went above its target, null while it is not above
     */
    private $webP95AboveSince;

    /**
     * @var PressureState
     */
    private $state;

    /**
     * @var ProtectionLog
     */
    private $protectionLog;

    public function __construct(
        MetricsStoreGateway $metrics,
        CoreLoadReader $load,
        LimitResolver $limits,
        ?callable $clock = null,
        ?ProtectionLog $protectionLog = null
    ) {
        $this->protectionLog = $protectionLog ?? new ProtectionLog();
        $this->metrics = $metrics;
        $this->load = $load;
        $this->limits = $limits;
        $this->clock = $clock ?? static function (): float {
            return hrtime(true) / 1e9;
        };
        $this->state = PressureState::normal();
    }

    /**
     * The pressure of the core a worker on this database connection sees, with the configured metrics store and the
     * system limits.
     *
     * @param AdapterInterface $db
     * @param RuntimeConfig $config
     * @return self
     */
    public static function fromConfig(AdapterInterface $db, RuntimeConfig $config): self
    {
        return new self(MetricsStoreGateway::fromConfig($config), new CoreLoadReader($db), LimitResolver::fromConfig());
    }

    /**
     * The core's pressure: a fresh sample when the last is 30 s old or more, else the last state.
     *
     * @return PressureState
     */
    public function state(): PressureState
    {
        $now = ($this->clock)();
        if ($this->sampledAt === null || $now - $this->sampledAt >= self::SAMPLE_SECONDS) {
            if ($this->sampledAt !== null && $now - $this->sampledAt > 2 * self::SAMPLE_SECONDS) {
                // Samples stopped in between: "sustained" needs continuous evidence, so the 2 minutes start over.
                $this->webP95AboveSince = null;
            }
            $this->sampledAt = $now;
            $previous = $this->state;
            $this->state = $this->sample($now);
            $this->logState($previous, $this->state);
        }

        return $this->state;
    }

    /**
     * One backpressure.state line per sample while the core is not normal (the alert counts them over time), and one
     * when it goes back to normal.
     *
     * @param PressureState $previous
     * @param PressureState $current
     * @return void
     */
    private function logState(PressureState $previous, PressureState $current): void
    {
        if ($current->level() !== PressureState::NORMAL) {
            $this->protectionLog->backpressure('on', $current->level(), array_keys($current->reasons()));
        } elseif ($previous->level() !== PressureState::NORMAL) {
            $this->protectionLog->backpressure('off', PressureState::NORMAL, []);
        }
    }

    /**
     * @param float $now
     * @return PressureState
     */
    private function sample(float $now): PressureState
    {
        $reasons = [];

        $webP95 = $this->webP95Reason($now);
        if ($webP95 !== null) {
            $reasons[PressureState::REASON_WEB_P95] = $webP95;
        }
        $pool = $this->dbPoolReason();
        if ($pool !== null) {
            $reasons[PressureState::REASON_DB_POOL] = $pool;
        }
        $ceiling = $this->queueCeilingReason();
        if ($ceiling !== null) {
            $reasons[PressureState::REASON_QUEUE_CEILING] = $ceiling;
        }

        return new PressureState($reasons);
    }

    /**
     * @param float $now
     * @return string|null
     */
    private function webP95Reason(float $now): ?string
    {
        $p95 = $this->metrics->webP95Ms();
        $target = $p95 === null ? null : $this->limit('backpressure.webP95Ms');
        if ($p95 === null || $target === null || $p95 <= $target) {
            $this->webP95AboveSince = null;

            return null;
        }

        if ($this->webP95AboveSince === null) {
            $this->webP95AboveSince = $now;
        }
        $above = $now - $this->webP95AboveSince;
        if ($above < self::SUSTAIN_SECONDS) {
            return null;
        }

        return sprintf('web p95 %d ms above %d ms for %d s', (int) round($p95), $target, (int) $above);
    }

    /**
     * @return string|null
     */
    private function dbPoolReason(): ?string
    {
        $connections = $this->load->connections();
        if ($connections === null || $connections['max'] <= 0) {
            return null;
        }

        $percent = $this->limit('backpressure.dbPoolPercent');
        if ($percent === null) {
            return null;
        }
        $threshold = $connections['max'] * $percent / 100;
        if ($connections['inUse'] < $threshold) {
            return null;
        }

        return sprintf(
            'database connections %d of %d, at or above %s %%',
            $connections['inUse'],
            $connections['max'],
            $percent
        );
    }

    /**
     * @return string|null
     */
    private function queueCeilingReason(): ?string
    {
        $queued = $this->load->queuedJobs();
        if ($queued === null) {
            return null;
        }
        $ceiling = $this->limit('queue.ceiling');
        if ($ceiling === null || $queued < $ceiling) {
            return null;
        }

        return sprintf('%d queued jobs, at or above the ceiling of %d', $queued, $ceiling);
    }

    /**
     * A system limit, or null (logged) when it cannot be read: the Settings layer reads the database, and a failing
     * database must not turn the pressure check into an error (fail open).
     *
     * @param string $key
     * @return int|float|null
     */
    private function limit(string $key)
    {
        try {
            return $this->limits->effective($key);
        } catch (\Throwable $e) {
            global $logger;
            if ($logger) {
                $logger->warning('backpressure signal unavailable: limit ' . $key . ': ' . $e->getMessage());
            }

            return null;
        }
    }
}
