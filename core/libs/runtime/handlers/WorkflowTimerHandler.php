<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Workflows\QueuedStepResumer;
use Gaia\Libraries\Workflows\RunJournal;
use Gaia\Libraries\Workflows\TimerStepFiring;
use Gaia\Libraries\Workflows\WorkflowTimerJobs;

/**
 * Runs `workflow.timer` jobs (WorkflowTimerJobs): reads the step id from the payload and fires the timer step through
 * TimerStepFiring inside the job's transaction, so the resume it queues commits with the job. The job's dueAt is the
 * step's due time, so it is not checked again here. A step that no longer waits is left as it is and the job succeeds.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTimerHandler implements JobHandler
{
    /**
     * @var TimerStepFiring|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $firing;

    /**
     * @param TimerStepFiring|null $firing
     */
    public function __construct(?TimerStepFiring $firing = null)
    {
        $this->firing = $firing;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return WorkflowTimerJobs::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $stepId = $job->payload()['stepId'] ?? null;
        if (!is_string($stepId) || $stepId === '') {
            throw new NonRetryableJobError('A ' . WorkflowTimerJobs::KIND . ' job needs a stepId.');
        }

        $this->firing()->fire($stepId, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /**
     * @return TimerStepFiring
     */
    private function firing(): TimerStepFiring
    {
        if ($this->firing === null) {
            $this->firing = new TimerStepFiring(new RunJournal(), new QueuedStepResumer());
        }

        return $this->firing;
    }
}
