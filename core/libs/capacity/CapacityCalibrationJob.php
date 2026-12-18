<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Runtime\CorePressure;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\QueueCeilingReached;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Runs a capacity calibration (Runtime D-016) as `capacity.calibrate` jobs on the internal lane, in two phases.
 *
 * - start (the job queued with the row, keyed `capacity.calibrate:<id>`): a `queued` row becomes `running`; the
 *   database write rate is measured (CapacityMeasurements), then 50 no-op `capacity.probe` jobs are queued on each of
 *   the internal, external, agent and bulk lanes (no concurrency key) and a collect job is queued a few seconds later.
 *   The probes commit with the job, so other workers run them while no worker waits on them.
 * - collect (keyed `capacity.calibrate:<id>:<poll>`, a new key each time, as the running job's own key is live):
 *   while some lane still has queued or leased probes and the time budget (`capacity.calibrate`'s job time budget,
 *   counted from the start) is not up, it queues itself again. Then it cancels the probes left (a lane with no live
 *   worker), reads the live workers and the pool, and stores the result as `done` (CalibrationResult).
 *
 * Under core pressure (CorePressure) either phase cancels what it queued and ends the row as `skipped`, so the
 * benchmark never competes with users. A row that is no longer `queued` (start) or `running` (collect) is left alone,
 * so a job run twice does nothing twice.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityCalibrationJob
{
    public const KIND = 'capacity.calibrate';

    public const PROBE_KIND = 'capacity.probe';

    public const LANE = 'internal';

    /**
     * The probed lanes. Bulk comes first: its enqueue is the one refused at the queue ceiling, and a refusal must come
     * before any other probe is queued.
     */
    public const PROBE_LANES = ['bulk', 'internal', 'external', 'agent'];

    public const PROBES_PER_LANE = 50;

    /**
     * How long the collect job waits between two looks at the probes.
     */
    public const POLL_SECONDS = 2;

    /**
     * Calibrations and their probes run ahead of normal work, so a probe's time is its own overhead, not a wait.
     */
    public const PRIORITY = 10;

    private const START = 'start';

    private const COLLECT = 'collect';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var CapacityMeasurements
     */
    private $measurements;

    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @var CorePressure|null
     */
    private $pressure;

    /**
     * @var callable(): int Unix seconds
     */
    private $clock;

    /**
     * @param AdapterInterface $db The connection the calibration rows are written on (the job's)
     * @param JobQueue $jobs The queue on that connection
     * @param CapacityMeasurements $measurements
     * @param RuntimeConfig $config The time budget, the open lanes and the heartbeat deadline
     * @param CorePressure|null $pressure The core's pressure; never pressured when null
     * @param callable|null $clock fn(): int, unix seconds
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        CapacityMeasurements $measurements,
        RuntimeConfig $config,
        ?CorePressure $pressure = null,
        ?callable $clock = null
    ) {
        $this->db = $db;
        $this->jobs = $jobs;
        $this->measurements = $measurements;
        $this->config = $config;
        $this->pressure = $pressure;
        $this->clock = $clock ?? function (): int {
            return time();
        };
    }

    /**
     * Queue the start job of a calibration, in the caller's transaction.
     *
     * @param string $calibrationId
     * @return void
     */
    public function queue(string $calibrationId): void
    {
        $this->jobs->enqueue(new NewJob(self::LANE, self::KIND, ['calibrationId' => $calibrationId], [
            'priority' => self::PRIORITY,
            'idempotencyKey' => self::KIND . ':' . $calibrationId,
        ]));
    }

    /**
     * Run one phase of a calibration, in the job's transaction.
     *
     * @param array $payload
     * @return string|null The calibration's status after this phase; null when the row was left alone
     * @throws NonRetryableJobError When the payload names no calibration, an unknown phase or a collect with no deadline
     */
    public function run(array $payload): ?string
    {
        $id = isset($payload['calibrationId']) && is_string($payload['calibrationId']) ? $payload['calibrationId'] : '';
        if ($id === '') {
            throw new NonRetryableJobError('A capacity.calibrate job needs a calibrationId.');
        }
        $phase = $payload['phase'] ?? self::START;
        if ($phase !== self::START && $phase !== self::COLLECT) {
            throw new NonRetryableJobError('A capacity.calibrate job has an unknown phase.');
        }
        if ($phase === self::COLLECT && !is_int($payload['deadline'] ?? null)) {
            throw new NonRetryableJobError('A capacity.calibrate collect job needs a deadline.');
        }
        $status = $this->lockedStatus($id);
        if ($phase === self::COLLECT) {
            return $status === CalibrationStatus::RUNNING ? $this->collect($id, $payload) : null;
        }

        return $status === CalibrationStatus::QUEUED ? $this->start($id) : null;
    }

    /**
     * Mark a calibration failed, unless it already ended (its job ran out of attempts).
     *
     * @param string $calibrationId
     * @return void
     */
    public function fail(string $calibrationId): void
    {
        $this->db->execute(
            'UPDATE capacity_calibrations SET status = ?, "dateModified" = ? WHERE id = ? AND status IN (?, ?)',
            [
                CalibrationStatus::FAILED,
                gmdate('Y-m-d H:i:s'),
                $calibrationId,
                CalibrationStatus::QUEUED,
                CalibrationStatus::RUNNING,
            ]
        );
    }

    /**
     * @param string $id
     * @return string
     */
    private function start(string $id): string
    {
        if ($this->pressured()) {
            return $this->mark($id, CalibrationStatus::SKIPPED);
        }
        $this->mark($id, CalibrationStatus::RUNNING);
        $writes = $this->measurements->dbWritesPerHour();

        $probes = [];
        foreach (self::PROBE_LANES as $lane) {
            if (!$this->config->isOpenLane($lane)) {
                continue;
            }
            try {
                $probes[$lane] = $this->queueProbes($id, $lane);
            } catch (QueueCeilingReached $ceiling) {
                // Only the bulk lane is refused, and it is queued first: nothing was queued yet.
                return $this->mark($id, CalibrationStatus::SKIPPED);
            }
        }
        $this->queueCollect($id, [
            'poll' => 1,
            'deadline' => ($this->clock)() + $this->config->timeBudgetSeconds(self::KIND),
            'dbWritesPerHour' => $writes,
            'probes' => $probes,
        ]);

        return CalibrationStatus::RUNNING;
    }

    /**
     * @param string $id
     * @param array $payload
     * @return string
     */
    private function collect(string $id, array $payload): string
    {
        $probes = self::probesOf($payload);
        $ids = array_merge([], ...array_values($probes));
        if ($this->pressured()) {
            $this->cancel($this->measurements->liveProbes($ids), $probes);

            return $this->mark($id, CalibrationStatus::SKIPPED);
        }

        $ran = $this->measurements->probes($ids);
        $live = array_sum(array_map(function ($lane) {
            return $lane['live'];
        }, $ran));
        if ($live > 0 && ($this->clock)() < $payload['deadline']) {
            $this->queueCollect($id, array_replace($payload, ['poll' => (int) ($payload['poll'] ?? 1) + 1]));

            return CalibrationStatus::RUNNING;
        }

        $cancelled = $this->cancel($this->measurements->liveProbes($ids), $probes);
        if (array_sum($cancelled) > 0) {
            // Read again: a probe may have finished between the first read and the cancel.
            $ran = $this->measurements->probes($ids);
        }
        $lanes = array_keys($probes);
        $result = CalibrationResult::build(
            $lanes,
            $this->measurements->liveWorkers($lanes, $this->config->heartbeatDeadlineSeconds()),
            $ran,
            $cancelled,
            (int) ($payload['dbWritesPerHour'] ?? 0),
            $this->measurements->connectionPool(),
            gmdate('Y-m-d H:i:s')
        );

        return $this->mark($id, CalibrationStatus::DONE, json_encode($result));
    }

    /**
     * @param string $id
     * @param string $lane
     * @return string[] The probe jobs' ids
     */
    private function queueProbes(string $id, string $lane): array
    {
        $ids = [];
        for ($probe = 1; $probe <= self::PROBES_PER_LANE; $probe++) {
            $row = $this->jobs->enqueue(new NewJob($lane, self::PROBE_KIND, ['calibrationId' => $id], [
                'priority' => self::PRIORITY,
                'idempotencyKey' => self::PROBE_KIND . ':' . $id . ':' . $lane . ':' . $probe,
            ]));
            $ids[] = (string) $row['id'];
        }

        return $ids;
    }

    /**
     * @param string $id
     * @param array $state poll, deadline, dbWritesPerHour, probes
     * @return void
     */
    private function queueCollect(string $id, array $state): void
    {
        $poll = (int) $state['poll'];
        $this->jobs->enqueue(new NewJob(
            self::LANE,
            self::KIND,
            ['calibrationId' => $id, 'phase' => self::COLLECT] + $state,
            [
                'priority' => self::PRIORITY,
                'idempotencyKey' => self::KIND . ':' . $id . ':' . $poll,
                'dueAt' => (new \DateTimeImmutable('@' . (($this->clock)() + self::POLL_SECONDS))),
            ]
        ));
    }

    /**
     * Cancel the probes left.
     *
     * @param string[] $live The live probe jobs
     * @param array<string, string[]> $probes The probe jobs by lane
     * @return array<string, int> How many were cancelled, by lane
     */
    private function cancel(array $live, array $probes): array
    {
        $cancelled = [];
        foreach ($probes as $lane => $ids) {
            $cancelled[$lane] = 0;
            foreach (array_intersect($ids, $live) as $jobId) {
                if ($this->jobs->cancel($jobId)) {
                    $cancelled[$lane]++;
                }
            }
        }

        return $cancelled;
    }

    /**
     * @return bool
     */
    private function pressured(): bool
    {
        return $this->pressure !== null && $this->pressure->state()->isUnderPressure();
    }

    /**
     * @param string $id
     * @return string|null The row's status, locked for this job's transaction; null when there is no such row
     */
    private function lockedStatus(string $id): ?string
    {
        $row = $this->db->fetchOne(
            'SELECT status FROM capacity_calibrations WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$id]
        );

        return $row ? (string) $row['status'] : null;
    }

    /**
     * @param string $id
     * @param string $status
     * @param string|null $result
     * @return string The status
     */
    private function mark(string $id, string $status, ?string $result = null): string
    {
        $this->db->execute(
            'UPDATE capacity_calibrations SET status = ?, result = COALESCE(?, result), "dateModified" = ? WHERE id = ?',
            [$status, $result, gmdate('Y-m-d H:i:s'), $id]
        );

        return $status;
    }

    /**
     * @param array $payload
     * @return array<string, string[]>
     */
    private static function probesOf(array $payload): array
    {
        $probes = [];
        foreach (is_array($payload['probes'] ?? null) ? $payload['probes'] : [] as $lane => $ids) {
            if (is_string($lane) && is_array($ids)) {
                $probes[$lane] = array_values(array_filter(array_map('strval', $ids), 'strlen'));
            }
        }

        return $probes;
    }
}
