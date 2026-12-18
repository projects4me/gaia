<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Capacitycalibration Controller: start (create) and read capacity calibrations (Runtime D-016). A calibration is
 * queued as a `capacity.calibrate` job in the save's transaction; its result is read back with GET.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacitycalibrationController extends RestController
{
    /**
     * The components this controller uses.
     *
     * @var array
     */
    public $uses = array('CapacityCalibrationQueue');
}
