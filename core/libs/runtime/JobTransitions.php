<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * The status changes an operator may make to a job through the API (Runtime D-008): a dead job is queued again
 * (replay) and a queued or leased job is cancelled. Every other change is refused; the queue makes each one in a
 * single conditional write, so a job that moved on in the meantime is refused too.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobTransitions
{
    /**
     * The status that replays a dead job.
     */
    public const REPLAY = 'queued';

    /**
     * The status that cancels a queued or leased job.
     */
    public const CANCEL = 'cancelled';

    /**
     * @var JobQueue
     */
    private $queue;

    /**
     * @param JobQueue $queue
     */
    public function __construct(JobQueue $queue)
    {
        $this->queue = $queue;
    }

    /**
     * Move the job to the status.
     *
     * @param  string $jobId
     * @param  string $status queued (replay) or cancelled
     * @return void
     * @throws \InvalidArgumentException When the status is neither
     * @throws JobTransitionRefused When the job's status does not allow the change
     */
    public function apply(string $jobId, string $status): void
    {
        if ($status === self::REPLAY) {
            if (!$this->queue->replay($jobId)) {
                throw new JobTransitionRefused(
                    'Only a dead job can be replayed, and only while no queued or leased job has its idempotency key.'
                );
            }
            return;
        }
        if ($status === self::CANCEL) {
            if (!$this->queue->cancel($jobId)) {
                throw new JobTransitionRefused('Only a queued or leased job can be cancelled.');
            }
            return;
        }

        throw new \InvalidArgumentException(
            "A job's status can only be set to '" . self::REPLAY . "' (replay) or '" . self::CANCEL . "'."
        );
    }
}
