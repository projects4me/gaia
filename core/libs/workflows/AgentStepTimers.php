<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * Queues the deadline timers of a 'Run agent' step (PP-004, PP-005; Clock D-003): a
 * workflow.actor.claim_timeout job due at the step's claimBy and a workflow.actor.finish_timeout job due at its
 * finishBy. Both are expected timers, so the overdue view reports one that has not run by its dueAt plus the timer
 * grace. Each is keyed by the step and the deadline, so it is queued once while its job is live. The payload carries
 * the step id (and, for a user task, its resolved escalation); the handlers read the step and time it out when it is still waiting (ActorStepTimeouts).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStepTimers
{
    /**
     * The job kind of the claim deadline.
     */
    public const CLAIM_KIND = 'workflow.actor.claim_timeout';

    /**
     * The job kind of the finish deadline.
     */
    public const FINISH_KIND = 'workflow.actor.finish_timeout';

    /**
     * The lane the timers run on: they write only Gaia's own rows.
     */
    public const LANE = SideEffectClass::LANE_INTERNAL;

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
     * Queues both timers of a step.
     *
     * @param  array $step id, runId, claimBy and finishBy (UTC, as RunJournal::now()).
     * @return void
     */
    public function queue(array $step)
    {
        $this->queueClaim($step);
        $this->queueFinish($step);
    }

    /**
     * @param  array $step id, runId, claimBy.
     * @return void
     */
    public function queueClaim(array $step)
    {
        $this->queueTimer(self::CLAIM_KIND, 'claim', $step, $step['claimBy'] ?? null);
    }

    /**
     * @param  array $step id, runId, finishBy.
     * @return void
     */
    public function queueFinish(array $step)
    {
        $payload = isset($step['escalation']) ? ['escalation' => $step['escalation']] : [];
        $this->queueTimer(self::FINISH_KIND, 'finish', $step, $step['finishBy'] ?? null, $payload);
    }

    /**
     * The idempotency key of a step's timer.
     *
     * @param  string $stepId
     * @param  string $deadline claim or finish
     * @return string
     */
    public static function key($stepId, $deadline)
    {
        return "actor-timeout:{$stepId}:{$deadline}";
    }

    /**
     * @param  string $kind
     * @param  string $deadline claim or finish
     * @param  array  $step
     * @param  string|null $dueAt UTC date and time; a step without the deadline gets no timer
     * @param  array       $payload More for the job's payload than the step id.
     * @return void
     */
    private function queueTimer($kind, $deadline, array $step, $dueAt, array $payload = [])
    {
        if ($dueAt === null || $dueAt === '') {
            return;
        }
        $stepId = (string) $step['id'];
        $this->jobs->enqueue(new NewJob(
            self::LANE,
            $kind,
            ['stepId' => $stepId] + $payload,
            [
                'dueAt' => new \DateTimeImmutable((string) $dueAt, new \DateTimeZone('UTC')),
                'expected' => true,
                'idempotencyKey' => self::key($stepId, $deadline),
                'runId' => isset($step['runId']) ? (string) $step['runId'] : null,
                'stepId' => $stepId,
                'traceparent' => RunTrace::of(isset($step['runId']) ? $step['runId'] : null),
            ]
        ));
    }
}
