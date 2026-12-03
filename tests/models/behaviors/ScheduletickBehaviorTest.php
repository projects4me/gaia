<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Schedules\ScheduleRegistry;
use Gaia\MVC\Models\Behaviors\scheduletickBehavior;
use PHPUnit\Framework\TestCase;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for scheduletickBehavior (Schedules D-001): a known name, a valid
 * slot on the schedule's interval stored in UTC, and the received status.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduletickBehaviorTest extends TestCase
{
    /**
     * @return void
     */
    public function testATickOnItsIntervalIsStoredInUtcAsReceived()
    {
        $model = $this->model(['name' => 'docs.reconcile', 'slot' => '2026-12-03T15:00:00+05:00', 'status' => 'done']);

        $this->assertTrue($this->create($model));
        $this->assertSame('2026-12-03 10:00:00', $model->slot);
        $this->assertSame('received', $model->status);
    }

    /**
     * @return void
     */
    public function testMillisecondsOfZeroAreAccepted()
    {
        $model = $this->model(['name' => 'docs.reconcile', 'slot' => '2026-12-03T10:00:00.000Z']);

        $this->assertTrue($this->create($model));
        $this->assertSame('2026-12-03 10:00:00', $model->slot);
    }

    /**
     * @return void
     */
    public function testAnUnknownNameIsRejected()
    {
        $this->assertFalse($this->create($this->model(['name' => 'docs.other', 'slot' => '2026-12-03T10:00:00Z'], 'name')));
        $this->assertFalse($this->create($this->model(['slot' => '2026-12-03T10:00:00Z'], 'name')));
    }

    /**
     * @return void
     */
    public function testASlotThatIsNotADateTimeIsRejected()
    {
        $this->assertFalse($this->create($this->model(['name' => 'docs.reconcile', 'slot' => 'tomorrow'], 'ISO 8601')));
        $this->assertFalse($this->create($this->model(['name' => 'docs.reconcile'], 'ISO 8601')));
    }

    /**
     * @return void
     */
    public function testASlotOffTheIntervalIsRejected()
    {
        $model = $this->model(['name' => 'docs.reconcile', 'slot' => '2026-12-03T10:30:00Z'], '3600-second interval');

        $this->assertFalse($this->create($model));
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    private function create($model)
    {
        $registry = new ScheduleRegistry(['docs.reconcile' => ['interval' => 3600]]);

        return (new scheduletickBehavior([], $registry))->notify('beforeValidationOnCreate', $model);
    }

    /**
     * @param  array       $attributes
     * @param  string|null $expect     Text the one expected message contains (a field name or words); null for none
     * @return ModelInterface
     */
    private function model(array $attributes, $expect = null)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)->getMockForAbstractClass();
        if ($expect !== null) {
            $model->expects($this->once())->method('appendMessage')->with(
                $this->callback(function ($message) use ($expect) {
                    return $message->getField() === $expect || str_contains($message->getMessage(), $expect);
                })
            );
        }
        $model->name = null;
        $model->slot = null;
        foreach ($attributes as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }
}
