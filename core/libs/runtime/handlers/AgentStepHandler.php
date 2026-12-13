<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Workflows\AgentRunRequests;
use Gaia\Libraries\Workflows\AgentStepQueue;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRunLiveEvents;

/**
 * Runs `agent.step` jobs on the agent lane: publishes workflow.agent.run.requested
 * for a 'Run agent' step the run waits for, exactly as the inline runner does
 * (ids only, live-updates D-010, D-012). The agent itself runs elsewhere. A
 * publish that does not reach Hermes throws a retryable error, so the request
 * is retried with backoff and not lost; a repeated request is harmless because
 * the step's claim decides which runtime takes it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStepHandler implements JobHandler
{
    /**
     * @var AgentRunRequests|null Built on first use.
     */
    private $requests;

    /**
     * @param AgentRunRequests|null $requests
     */
    public function __construct(?AgentRunRequests $requests = null)
    {
        $this->requests = $requests;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return AgentStepQueue::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $step = $job->payload();
        foreach (['id', 'runId', 'workflowId', 'actorUserId'] as $key) {
            if (empty($step[$key])) {
                throw new NonRetryableJobError("An agent.step job needs a {$key}.");
            }
        }

        try {
            $this->requests()->requested($step);
        } catch (\Throwable $failure) {
            throw new RetryableJobError(
                "Agent run request for step {$step['id']} failed: {$failure->getMessage()}",
                0,
                $failure
            );
        }
    }

    /**
     * @return AgentRunRequests
     */
    private function requests(): AgentRunRequests
    {
        if ($this->requests === null) {
            $this->requests = new AgentRunLiveEvents();
        }

        return $this->requests;
    }
}
