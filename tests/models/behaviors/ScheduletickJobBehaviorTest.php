<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Schedules\ScheduleTickEnqueuer;
use Gaia\MVC\Models\Behaviors\scheduletickJobBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for scheduletickJobBehavior (Schedules D-001, PP-001): an inserted
 * tick queues one bulk schedule.handler job keyed <name>:<slot>, and a failure
 * to queue is thrown so the tick's save rolls back.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduletickJobBehaviorTest extends TestCase
{
    /**
     * @return void
     */
    public function testAnInsertedTickQueuesOneBulkHandlerJob()
    {
        $jobs = [];
        $queue = $this->createMock(JobQueue::class);
        $queue->expects($this->once())->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$jobs) {
            $jobs[] = $job;
            return ['id' => 'j1'];
        });

        $this->behavior($queue)->notify('afterCreate', $this->tick('2026-12-03 10:00:00'));

        $this->assertSame('bulk', $jobs[0]->lane());
        $this->assertSame('schedule.handler', $jobs[0]->kind());
        $this->assertSame('a.b:2026-12-03 10:00:00', $jobs[0]->idempotencyKey());
        $this->assertSame(['name' => 'a.b', 'slot' => '2026-12-03T10:00:00Z'], json_decode($jobs[0]->payload(), true));
    }

    /**
     * @return void
     */
    public function testAQueueFailureIsThrown()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->method('enqueue')->willThrowException(new \RuntimeException('queue down'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('queue down');
        $this->behavior($queue)->notify('afterCreate', $this->tick('2026-12-03 10:00:00'));
    }

    /**
     * @return void
     */
    public function testATickWithoutAValidSlotIsNotSilentlyKept()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->expects($this->never())->method('enqueue');

        $this->expectException(\UnexpectedValueException::class);
        $this->behavior($queue)->notify('afterCreate', $this->tick('not a slot'));
    }

    /**
     * @return void
     */
    public function testOtherEventsQueueNothing()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->expects($this->never())->method('enqueue');

        $behavior = $this->behavior($queue);
        $behavior->notify('afterUpdate', $this->tick('2026-12-03 10:00:00'));
        $behavior->notify('afterSave', $this->tick('2026-12-03 10:00:00'));
    }

    /**
     * @param  JobQueue $queue
     * @return scheduletickJobBehavior
     */
    private function behavior(JobQueue $queue): scheduletickJobBehavior
    {
        return new scheduletickJobBehavior([], new ScheduleTickEnqueuer($queue));
    }

    /**
     * @param  string $slot
     * @return \Phalcon\Mvc\ModelInterface
     */
    private function tick(string $slot)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)->getMockForAbstractClass();
        $model->name = 'a.b';
        $model->slot = $slot;

        return $model;
    }
}
