<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

/**
 * The states of a capacity calibration (Capacitycalibration.status, Runtime D-016): queued by the request or the
 * startup task, running while its probes run, then done with its result, skipped under core pressure, or failed when
 * its job ran out of attempts.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CalibrationStatus
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';
}
