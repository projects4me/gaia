<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * Queues the request that tells an agent's runtime about a 'Run agent' step as
 * an agent.step job on the agent lane, keyed by the step id so it is queued once
 * while its job is live. The payload carries ids only (live-updates D-010).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStepQueue
{
    /**
     * The job kind of an agent step request.
     */
    public const KIND = 'agent.step';

    /**
     * The lane agent steps run on.
     */
    public const LANE = 'agent';

    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @param JobQueue $jobs Queues on the connection of the caller's transaction.
     */
    public function __construct(JobQueue $jobs)
    {
        $this->jobs = $jobs;
    }

    /**
     * @param  array       $step        The agent request: id, runId, workflowId, actorUserId, entityType, entityId, delegable.
     * @param  string|null $traceparent
     * @return void
     */
    public function queue(array $step, $traceparent = null)
    {
        $payload = [];
        foreach (['id', 'runId', 'workflowId', 'actorUserId', 'entityType', 'entityId'] as $key) {
            $payload[$key] = isset($step[$key]) ? (string) $step[$key] : null;
        }
        $payload['delegable'] = !empty($step['delegable']);

        $this->jobs->enqueue(new NewJob(
            self::LANE,
            self::KIND,
            $payload,
            [
                'idempotencyKey' => (string) $step['id'],
                'runId' => (string) $step['runId'],
                'stepId' => (string) $step['id'],
                'traceparent' => $traceparent === null || $traceparent === '' ? null : (string) $traceparent,
            ]
        ));
    }
}
