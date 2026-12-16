<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Clock\ScheduleFiring;
use Gaia\Libraries\Runtime\Handlers\ScheduleFireHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\QueueCeilingReached;
use Gaia\Libraries\Runtime\RetryableJobError;
use PHPUnit\Framework\TestCase;

/**
 * A fire job whose bulk work is refused at the queue ceiling is retried, not finished (Reliability §4.3, Runtime D-015).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleFireHandlerTest extends TestCase
{
    /**
     * @return void
     */
    public function testARefusedBulkEnqueueFailsTheJobRetryably()
    {
        $firing = $this->createMock(ScheduleFiring::class);
        $firing->expects($this->once())->method('fire')->willThrowException(new QueueCeilingReached('at the ceiling'));
        $job = new Job([
            'id' => 'job-1', 'lane' => 'internal', 'kind' => 'schedule.fire', 'attempt' => 1,
            'payload' => json_encode(['scheduleId' => 's1', 'slot' => '2026-12-16T03:00:00Z']),
        ]);

        $this->expectException(RetryableJobError::class);
        (new ScheduleFireHandler($firing))->handle($job, new JobContext($this->createMock(JobQueue::class), 'job-1', 'w'));
    }
}
