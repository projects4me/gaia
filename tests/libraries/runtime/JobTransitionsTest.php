<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\JobTransitionRefused;
use Gaia\Libraries\Runtime\JobTransitions;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for JobTransitions: queued replays, cancelled cancels, anything else is refused, and a job whose status
 * the queue does not move is a refused transition.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobTransitionsTest extends TestCase
{
    /**
     * @return void
     */
    public function testQueuedReplaysAndCancelledCancels()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->expects($this->once())->method('replay')->with('j1')->willReturn(true);
        $queue->expects($this->once())->method('cancel')->with('j2')->willReturn(true);

        $transitions = new JobTransitions($queue);
        $transitions->apply('j1', 'queued');
        $transitions->apply('j2', 'cancelled');
    }

    /**
     * @return void
     */
    public function testAReplayTheQueueRefusesIsRefused()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->method('replay')->willReturn(false);

        $this->expectException(JobTransitionRefused::class);
        (new JobTransitions($queue))->apply('j1', 'queued');
    }

    /**
     * @return void
     */
    public function testACancelTheQueueRefusesIsRefused()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->method('cancel')->willReturn(false);

        $this->expectException(JobTransitionRefused::class);
        (new JobTransitions($queue))->apply('j1', 'cancelled');
    }

    /**
     * @return void
     */
    public function testAnyOtherStatusIsInvalid()
    {
        $queue = $this->createMock(JobQueue::class);
        $queue->expects($this->never())->method($this->anything());

        $this->expectException(\InvalidArgumentException::class);
        (new JobTransitions($queue))->apply('j1', 'succeeded');
    }
}
