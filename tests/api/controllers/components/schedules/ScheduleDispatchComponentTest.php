<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components\Schedules;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Schedules\ScheduleTickEnqueuer;
use Gaia\Libraries\Utils\TransactionScope;
use Gaia\MVC\REST\Controllers\Components\Schedules\ScheduleDispatchComponent;
use PHPUnit\Framework\TestCase;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Events\Event;

/**
 * Tests that a persisted tick queues its handler job and never runs the handler (Schedules D-001).
 *
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleDispatchComponentTest extends TestCase
{
    public function testATickQueuesOneBulkJobAndLeavesItsStatusToTheWorker()
    {
        $queue = new RecordingQueue();
        $tick = $this->tick();
        $this->fire($tick, $queue);

        $this->assertCount(1, $queue->jobs);
        $this->assertSame('bulk', $queue->jobs[0]->lane());
        $this->assertSame('schedule.handler', $queue->jobs[0]->kind());
        $this->assertSame('a.b:2026-12-03 10:00:00', $queue->jobs[0]->idempotencyKey());
        $this->assertSame(['name' => 'a.b', 'slot' => '2026-12-03T10:00:00Z'], json_decode($queue->jobs[0]->payload(), true));
        $this->assertSame('received', $tick->status);
        $this->assertSame(0, $tick->saves);
    }

    public function testAQueueFailureMarksTheTickFailedWithoutThrowing()
    {
        $queue = new RecordingQueue();
        $queue->fail = true;
        $tick = $this->tick();
        $this->fire($tick, $queue);

        $this->assertSame('failed', $tick->status);
        $this->assertSame(1, $tick->saves);
    }

    private function tick()
    {
        return new class {
            public $name = 'a.b';
            public $slot = '2026-12-03 10:00:00';
            public $status = 'received';
            public $saves = 0;

            public function save()
            {
                $this->saves++;

                return true;
            }
        };
    }

    private function fire($tick, JobQueue $queue)
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('isUnderTransaction')->willReturn(true);
        $component = new ScheduleDispatchComponent(new ScheduleTickEnqueuer($queue), new TransactionScope($db));
        $component->afterCreate(new Event('rest:afterCreate', null), null, $tick);
    }
}

class RecordingQueue implements JobQueue
{
    public $jobs = [];
    public $fail = false;

    public function enqueue(NewJob $job): array
    {
        if ($this->fail) {
            throw new \RuntimeException('queue down');
        }
        $this->jobs[] = $job;

        return ['id' => 'j1'];
    }

    public function claim(string $lane, string $worker, ?int $batch = null): array
    {
        return [];
    }

    public function renewLease(string $jobId, string $worker): bool
    {
        return true;
    }

    public function succeed(string $jobId, string $worker, \DateTimeInterface $startedAt): bool
    {
        return true;
    }

    public function fail(string $jobId, string $worker, \DateTimeInterface $startedAt, \Throwable $error): ?\Gaia\Libraries\Runtime\JobFailure
    {
        return null;
    }

    public function release(string $jobId, string $worker): bool
    {
        return true;
    }

    public function cancel(string $jobId): bool
    {
        return true;
    }

    public function replay(string $jobId): bool
    {
        return true;
    }

    public function cancelRunJobs(string $runId): void
    {
    }

    public function cancelRequested(string $jobId): bool
    {
        return false;
    }
}
