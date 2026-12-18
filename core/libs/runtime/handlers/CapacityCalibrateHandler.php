<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Capacity\CapacityCalibrationJob;
use Gaia\Libraries\Capacity\CapacityMeasurements;
use Gaia\Libraries\Runtime\CorePressure;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * Runs `capacity.calibrate` jobs (Runtime D-016) through CapacityCalibrationJob, inside the job's transaction. When
 * the job runs out of attempts, the calibration is marked failed.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityCalibrateHandler implements JobHandler
{
    /**
     * @var CapacityCalibrationJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $calibrations;

    /**
     * @param CapacityCalibrationJob|null $calibrations
     */
    public function __construct(?CapacityCalibrationJob $calibrations = null)
    {
        $this->calibrations = $calibrations;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return CapacityCalibrationJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $payload = $job->payload();
        $calibrations = $this->calibrations();
        $context->afterFailure(function (JobFailure $failure) use ($calibrations, $payload) {
            if ($failure->isDead() && is_string($payload['calibrationId'] ?? null)) {
                $calibrations->fail($payload['calibrationId']);
            }
        });
        $calibrations->run($payload);
    }

    /**
     * @return CapacityCalibrationJob
     */
    private function calibrations(): CapacityCalibrationJob
    {
        if ($this->calibrations === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $config = RuntimeConfig::fromSettings();
            $this->calibrations = new CapacityCalibrationJob(
                $db,
                new PostgresJobQueue($db, $config),
                new CapacityMeasurements($db),
                $config,
                CorePressure::fromConfig($db, $config)
            );
        }

        return $this->calibrations;
    }
}
