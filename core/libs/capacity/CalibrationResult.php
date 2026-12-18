<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

/**
 * Builds the `result` of a capacity calibration (Runtime D-016) from its measurements:
 * `{lanes: {<lane>: {workers, workerSecondsPerHour, jobOverheadMs: {p50, p95}|null, probes: {run, cancelled}}},
 * dbWritesPerHour, dbConnections: {max, inUse}|null, measuredAt}`. A worker runs one job at a time, so a lane's raw
 * capacity is its live workers times 3600 worker-seconds an hour; jobOverheadMs is null when no two probes of the
 * lane ran one after the other on a worker.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CalibrationResult
{
    /**
     * @param string[] $lanes The probed lanes
     * @param array<string, int> $workers Live workers by lane
     * @param array<string, array{run: int, live: int, p50: float|null, p95: float|null}> $probes How the probes ran
     * @param array<string, int> $cancelled Probes cancelled by lane
     * @param int $dbWritesPerHour
     * @param array{max: int, inUse: int}|null $connections
     * @param string $measuredAt UTC, Y-m-d H:i:s
     * @return array
     */
    public static function build(
        array $lanes,
        array $workers,
        array $probes,
        array $cancelled,
        int $dbWritesPerHour,
        ?array $connections,
        string $measuredAt
    ): array {
        $byLane = [];
        foreach ($lanes as $lane) {
            $count = (int) ($workers[$lane] ?? 0);
            $ran = $probes[$lane] ?? ['run' => 0, 'p50' => null, 'p95' => null];
            $byLane[$lane] = [
                'workers' => $count,
                'workerSecondsPerHour' => $count * 3600,
                'jobOverheadMs' => $ran['p50'] === null ? null : ['p50' => $ran['p50'], 'p95' => $ran['p95']],
                'probes' => ['run' => (int) $ran['run'], 'cancelled' => (int) ($cancelled[$lane] ?? 0)],
            ];
        }

        return [
            'lanes' => $byLane,
            'dbWritesPerHour' => $dbWritesPerHour,
            'dbConnections' => $connections,
            'measuredAt' => $measuredAt,
        ];
    }
}
