<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\Handlers\AgentStepHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Workflows\AgentRunRequests;
use Gaia\Libraries\Workflows\AgentStepQueue;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRunLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\Support\HermesPublisher;
use PHPUnit\Framework\TestCase;

/**
 * The agent lane's request of a 'Run agent' step: the queue's job, the handler that publishes it and the retry when
 * Hermes does not take it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStepHandlerTest extends TestCase
{
    /**
     * @return array
     */
    private function step(): array
    {
        return [
            'id' => 'step-1',
            'runId' => 'run-1',
            'workflowId' => 'wf-1',
            'actorUserId' => 'user-1',
            'entityType' => 'issue',
            'entityId' => 'issue-1',
            'delegable' => true,
            'prompt' => 'never queued',
        ];
    }

    /**
     * @param  array $payload
     * @return Job
     */
    private function job(array $payload): Job
    {
        return new Job([
            'id' => 'job-1', 'lane' => 'agent', 'kind' => 'agent.step', 'attempt' => 1,
            'payload' => json_encode($payload), 'runId' => 'run-1', 'stepId' => 'step-1',
        ]);
    }

    /**
     * @return JobContext
     */
    private function context(): JobContext
    {
        return new JobContext($this->createMock(JobQueue::class), 'job-1', 'worker-1');
    }

    /**
     * @return void
     */
    public function testTheRequestIsQueuedOnTheAgentLaneKeyedByTheStepWithIdsOnly()
    {
        $queued = [];
        $queue = $this->createMock(JobQueue::class);
        $queue->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });

        (new AgentStepQueue($queue))->queue($this->step(), '00-aaaa-bbbb-01');

        $this->assertCount(1, $queued);
        $this->assertSame('agent', $queued[0]->lane());
        $this->assertSame('agent.step', $queued[0]->kind());
        $this->assertSame('step-1', $queued[0]->idempotencyKey());
        $payload = json_decode($queued[0]->payload(), true);
        $this->assertArrayNotHasKey('prompt', $payload);
        $this->assertSame('user-1', $payload['actorUserId']);
        $this->assertTrue($payload['delegable']);
    }

    /**
     * @return void
     */
    public function testTheHandlerPublishesTheRequestFromTheJobPayload()
    {
        $seen = [];
        $requests = new class ($seen) implements AgentRunRequests {
            private $seen;

            public function __construct(&$seen)
            {
                $this->seen = &$seen;
            }

            public function requested(array $step)
            {
                $this->seen[] = $step;
            }
        };

        (new AgentStepHandler($requests))->handle($this->job($this->step()), $this->context());

        $this->assertCount(1, $seen);
        $this->assertSame('step-1', $seen[0]['id']);
        $this->assertTrue($seen[0]['delegable']);
    }

    /**
     * @return void
     */
    public function testAFailedPublishIsARetryableJobError()
    {
        $requests = new class implements AgentRunRequests {
            public function requested(array $step)
            {
                throw new \RuntimeException('Hermes is down');
            }
        };

        $this->expectException(RetryableJobError::class);
        (new AgentStepHandler($requests))->handle($this->job($this->step()), $this->context());
    }

    /**
     * @return void
     */
    public function testAPayloadWithoutAStepIsNotRetried()
    {
        $this->expectException(NonRetryableJobError::class);
        (new AgentStepHandler(new class implements AgentRunRequests {
            public function requested(array $step)
            {
            }
        }))->handle($this->job(['runId' => 'run-1']), $this->context());
    }

    /**
     * Hermes down: the publisher swallows the failure, so the request must throw for the job to be retried.
     *
     * @return void
     */
    public function testARequestHermesDidNotTakeThrows()
    {
        $down = function () {
            throw new \RuntimeException('connection refused');
        };
        $events = new AgentRunLiveEvents(new HermesPublisher($down));

        $this->expectException(\RuntimeException::class);
        $events->requested($this->step());
    }

    /**
     * @return void
     */
    public function testARequestHermesTookDoesNotThrow()
    {
        $sent = [];
        $events = new AgentRunLiveEvents(new HermesPublisher(function ($envelope) use (&$sent) {
            $sent[] = $envelope;
        }));

        $events->requested($this->step());

        $this->assertCount(2, $sent);
    }
}
