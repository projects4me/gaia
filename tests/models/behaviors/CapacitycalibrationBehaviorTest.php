<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\MVC\Models\Behaviors\capacitycalibrationBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests capacitycalibrationBehavior (Runtime D-016): a new calibration is stored queued with no result whatever the
 * request sent, and a calibration is never changed by a request.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacitycalibrationBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    public function testANewCalibrationIsStoredQueuedWithNoResult()
    {
        $model = $this->model(['status' => 'done', 'result' => '{"forged":true}', 'deleted' => 1]);

        $this->assertTrue((new capacitycalibrationBehavior())->notify('beforeValidationOnCreate', $model));
        $this->assertSame('queued', $model->status);
        $this->assertNull($model->result);
        $this->assertSame(0, $model->deleted);
    }

    public function testACalibrationCannotBeChanged()
    {
        $model = $this->model(['status' => 'done']);

        $this->assertFalse((new capacitycalibrationBehavior())->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['A capacity calibration cannot be changed.'], $model->messages);
    }
}
