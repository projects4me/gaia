<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * Queues the timer of a waiting timer step (Clock D-007): a workflow.timer job on the internal lane due at the step's
 * due time, expected (so the overdue view reports it when it has not run by its dueAt plus the timer grace, D-003),
 * carrying the step and its run. It is keyed by the step, so it is queued once while its job is live; the key is not
 * the bare step id, which the step's workflow.resume job uses (QueuedStepResumer) while the timer is still leased.
 * Cancelling the run cancels the timer with the run's other jobs (RunCancellation).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTimerJobs
{
    /**
     * The job kind of a timer step's timer.
     */
    public const KIND = 'workflow.timer';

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
     * Queues the step's timer.
     *
     * @param  string $runId
     * @param  string $stepId
     * @param  string $dueAt UTC date and time, as RunJournal::now().
     * @return void
     */
    public function queue($runId, $stepId, $dueAt)
    {
        $this->jobs->enqueue(new NewJob(
            self::LANE,
            self::KIND,
            ['stepId' => (string) $stepId],
            [
                'dueAt' => new \DateTimeImmutable((string) $dueAt, new \DateTimeZone('UTC')),
                'expected' => true,
                'idempotencyKey' => self::key($stepId),
                'runId' => (string) $runId,
                'stepId' => (string) $stepId,
                'traceparent' => RunTrace::of($runId),
            ]
        ));
    }

    /**
     * The idempotency key of a step's timer.
     *
     * @param  string $stepId
     * @return string
     */
    public static function key($stepId)
    {
        return 'workflow-timer:' . $stepId;
    }
}
