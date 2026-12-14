<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\StepRetryPolicy;
use Gaia\Libraries\Workflows\WorkflowStepQueue;
use PHPUnit\Framework\TestCase;

/**
 * Tests a step's own retry policy: what the system maximum allows and what the queued step job carries.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StepRetryPolicyTest extends TestCase
{
    public function testTheMaximaComeFromConfiguration()
    {
        $config = new RuntimeConfig(['retry' => ['limits' => ['maxAttempts' => 3]]]);

        $this->assertNull(StepRetryPolicy::error('retry', ['maxAttempts' => '3'], $config));
        $this->assertSame(
            'config.retry.maxAttempts must be at most 3, the system maximum.',
            StepRetryPolicy::error('retry', ['maxAttempts' => '4'], $config)
        );
        $this->assertSame(20, (new RuntimeConfig())->retryLimits()['maxAttempts']);
    }

    public function testTheJobCarriesTheOverriddenValues()
    {
        $this->assertSame(
            ['maxAttempts' => 2, 'retry' => ['baseSeconds' => 5, 'maxBackoffSeconds' => 60]],
            StepRetryPolicy::forJob(['retry' => ['maxAttempts' => '2', 'backoffBase' => '5', 'backoffMax' => 60]])
        );
        $this->assertSame(['maxAttempts' => null, 'retry' => []], StepRetryPolicy::forJob(['body' => 'x']));
    }

    public function testTheStepIsQueuedWithItsOwnPolicy()
    {
        $queued = [];
        $jobs = $this->createMock(JobQueue::class);
        $jobs->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });
        $queue = new WorkflowStepQueue($jobs);

        $queue->queue('notify', 'run-1', 'n1', 2, 1, null, 't1', ['retry' => ['maxAttempts' => '2', 'backoffBase' => '7']]);
        $queue->queue('notify', 'run-1', 'n2', 3, 1, null, 't1');

        $this->assertSame(2, $queued[0]->maxAttempts());
        $this->assertSame(['baseSeconds' => 7], NewJob::retryOf($queued[0]->payload()));
        $this->assertNull($queued[1]->maxAttempts());
        $this->assertSame([], NewJob::retryOf($queued[1]->payload()));
    }
}
