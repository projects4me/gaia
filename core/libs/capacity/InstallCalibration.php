<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Runtime\StartupTask;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Calibrates a new installation (Runtime D-016): at worker start, creates one capacity calibration, with its
 * `capacity.calibrate` job, when none is `done` and none is queued or running. The system creates it, so it has no
 * creating user. Idempotent: under a transaction-level advisory lock, so workers starting together create one.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InstallCalibration implements StartupTask
{
    /**
     * The advisory lock the task holds while it looks and writes.
     */
    public const LOCK = 'capacity-install-calibration';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var CapacityCalibrationJob
     */
    private $calibrations;

    /**
     * @param AdapterInterface $db The connection the row and its job are written on
     * @param CapacityCalibrationJob $calibrations Queues the job, on a queue on that connection
     */
    public function __construct(AdapterInterface $db, CapacityCalibrationJob $calibrations)
    {
        $this->db = $db;
        $this->calibrations = $calibrations;
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'capacity install calibration';
    }

    /**
     * Create the calibration when the installation has none done or under way.
     *
     * @return string|null The new calibration's id; null when none was needed
     * @throws \Throwable What the database threw, after rolling back
     */
    public function run(): ?string
    {
        $this->db->begin();
        try {
            $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', Enum::FETCH_NUM, [self::LOCK]);
            $exists = $this->db->fetchOne(
                'SELECT 1 AS found FROM capacity_calibrations WHERE deleted = false AND status IN (?, ?, ?) LIMIT 1',
                Enum::FETCH_ASSOC,
                [CalibrationStatus::DONE, CalibrationStatus::QUEUED, CalibrationStatus::RUNNING]
            );
            $id = null;
            if (!$exists) {
                $id = create_guid();
                $now = gmdate('Y-m-d H:i:s');
                $this->db->execute(
                    'INSERT INTO capacity_calibrations (id, status, result, "createdUser", "createdUserName",'
                    . ' "dateCreated", "dateModified", deleted) VALUES (?, ?, NULL, NULL, NULL, ?, ?, false)',
                    [$id, CalibrationStatus::QUEUED, $now, $now]
                );
                $this->calibrations->queue($id);
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->isUnderTransaction()) {
                $this->db->rollback();
            }
            throw $error;
        }

        return $id;
    }
}
