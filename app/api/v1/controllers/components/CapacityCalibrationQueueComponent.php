<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Capacity\CapacityCalibrationJob;
use Gaia\Libraries\Capacity\CapacityMeasurements;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Events\Event;

/**
 * Queues the `capacity.calibrate` job of a new capacity calibration in the transaction that saves it (Runtime D-001,
 * D-016), so the row and its job commit together or not at all.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityCalibrationQueueComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The new Capacitycalibration, inside the save's transaction.
     * @return void
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $db = $model->getWriteConnection();
        $config = RuntimeConfig::fromSettings();
        (new CapacityCalibrationJob($db, new PostgresJobQueue($db, $config), new CapacityMeasurements($db), $config))
            ->queue((string) $model->id);
    }
}
