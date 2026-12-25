<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * What the server can carry (Capacity D-001): the worker-seconds per hour of each lane and the job overhead per job
 * from the latest done `Capacitycalibration` (Runtime D-016), else the live workers × 3600 with no overhead; the
 * database write rate from the calibration only (null without one, so the write check is skipped).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityBaseline
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var CapacityMeasurements
     */
    private $measurements;

    /**
     * @var int
     */
    private $heartbeatDeadlineSeconds;

    /**
     * @param AdapterInterface $db
     * @param CapacityMeasurements $measurements Counts the live workers when there is no calibration
     * @param int $heartbeatDeadlineSeconds A worker not seen for longer is not live (Runtime D-010)
     */
    public function __construct(AdapterInterface $db, CapacityMeasurements $measurements, int $heartbeatDeadlineSeconds)
    {
        $this->db = $db;
        $this->measurements = $measurements;
        $this->heartbeatDeadlineSeconds = $heartbeatDeadlineSeconds;
    }

    /**
     * @param string[] $lanes The lanes to read
     * @return array{calibrated: bool, lanes: array<string, array{workerSecondsPerHour: int, jobOverheadMs: float}>,
     *     dbWritesPerHour: int|null}
     */
    public function read(array $lanes): array
    {
        $result = $this->latestCalibration();
        $calibrated = is_array($result) && is_array($result['lanes'] ?? null);
        $missing = $calibrated ? array_values(array_diff($lanes, array_keys($result['lanes']))) : $lanes;
        $live = $missing === [] ? [] : $this->measurements->liveWorkers($missing, $this->heartbeatDeadlineSeconds);

        $byLane = [];
        foreach ($lanes as $lane) {
            if (isset($live[$lane]) || !$calibrated || !isset($result['lanes'][$lane])) {
                $byLane[$lane] = ['workerSecondsPerHour' => (int) ($live[$lane] ?? 0) * 3600, 'jobOverheadMs' => 0.0];
                continue;
            }
            $measured = $result['lanes'][$lane];
            $byLane[$lane] = [
                'workerSecondsPerHour' => (int) ($measured['workerSecondsPerHour'] ?? 0),
                'jobOverheadMs' => (float) ($measured['jobOverheadMs']['p95'] ?? 0),
            ];
        }

        return [
            'calibrated' => $calibrated,
            'lanes' => $byLane,
            'dbWritesPerHour' => $calibrated && isset($result['dbWritesPerHour']) ? (int) $result['dbWritesPerHour'] : null,
        ];
    }

    /**
     * @return array|null The result of the latest done calibration
     */
    private function latestCalibration(): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT result FROM capacity_calibrations WHERE status = ? AND deleted = false AND result IS NOT NULL'
            . ' ORDER BY "dateModified" DESC, id DESC LIMIT 1',
            Enum::FETCH_ASSOC,
            [CalibrationStatus::DONE]
        );
        if (!$row) {
            return null;
        }
        $result = json_decode((string) $row['result'], true);

        return is_array($result) ? $result : null;
    }
}
