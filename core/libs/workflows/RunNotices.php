<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Tells the outside where a saved run stands: the agents' runtimes about the
 * run's 'Run agent' steps once it waits for them, and the workflow.run.finished
 * notice once it completes or fails. Both fail open: a failure to tell is
 * logged and never touches the run. Callers tell only after the run's state is
 * saved (the inline runner after its journal write, the durable step job after
 * the job's transaction commits).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunNotices
{
    /**
     * @var AgentRunRequests|null
     */
    private $requests;

    /**
     * @var WorkflowRunEvents|null
     */
    private $runEvents;

    /**
     * @param AgentRunRequests|null  $requests  Tells agents' runtimes about their steps; none when null.
     * @param WorkflowRunEvents|null $runEvents Told when a run completes or fails; none when null.
     */
    public function __construct(?AgentRunRequests $requests = null, ?WorkflowRunEvents $runEvents = null)
    {
        $this->requests = $requests;
        $this->runEvents = $runEvents;
    }

    /**
     * Tells what the run's state calls for, emptying the context's agent requests.
     *
     * @param  RunContext $context
     * @param  string     $status The run's saved status.
     * @return void
     */
    public function told(RunContext $context, $status)
    {
        $this->requestAgents($context, $status);
        $this->announceEnd($context, $status);
    }

    /**
     * Tells the agents' runtimes about the run's 'Run agent' steps, now that
     * the run is saved as waiting for them. A run that does not wait tells nobody.
     *
     * @param  RunContext $context
     * @param  string     $status
     * @return void
     */
    private function requestAgents(RunContext $context, $status)
    {
        foreach ($context->takeAgentRequests() as $step) {
            if ($this->requests === null || $status !== RunStatus::WAITING) {
                continue;
            }
            try {
                $this->requests->requested($step);
            } catch (\Throwable $exception) {
                $this->log("Agent run request for step {$step['id']} failed: {$exception->getMessage()}");
            }
        }
    }

    /**
     * Tells the outside the run ended. A waiting or running run has not.
     *
     * @param  RunContext $context
     * @param  string     $status
     * @return void
     */
    private function announceEnd(RunContext $context, $status)
    {
        if ($this->runEvents === null || !in_array($status, [RunStatus::COMPLETED, RunStatus::FAILED], true)) {
            return;
        }
        $payload = $context->payload;
        $resource = isset($payload['resource']) && is_array($payload['resource']) ? $payload['resource'] : [];
        try {
            $this->runEvents->finished([
                'runId' => $context->runId,
                'workflowId' => $context->workflow['id'],
                'projectId' => isset($payload['projectId']) ? $payload['projectId'] : null,
                'status' => $status,
                'test' => false,
                'entityType' => isset($resource['type']) ? $resource['type'] : null,
                'entityId' => isset($resource['id']) ? $resource['id'] : null,
            ]);
        } catch (\Throwable $exception) {
            $this->log("Run {$context->runId} end could not be announced: {$exception->getMessage()}");
        }
    }

    /**
     * @param  string $message
     * @return void
     */
    private function log($message)
    {
        global $logger;

        if ($logger) {
            $logger->error($message);
        }
    }
}
