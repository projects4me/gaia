<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Capacity\CapacityCalibrationJob;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Runs `capacity.probe` jobs (Runtime D-016): they do nothing, so the time a worker takes per probe is the runtime's own
 * overhead per job, which the capacity calibration measures.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityProbeHandler implements JobHandler
{
    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return CapacityCalibrationJob::PROBE_KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
    }
}
