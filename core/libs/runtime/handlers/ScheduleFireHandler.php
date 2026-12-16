<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Clock\ScheduleFireJobs;
use Gaia\Libraries\Clock\ScheduleFiring;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\QueueCeilingReached;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Schedules\ScheduleSlot;

/**
 * Runs `schedule.fire` jobs (Clock D-001): fires the payload's schedule for the payload's slot through
 * ScheduleFiring, inside the job's transaction, so the work, the next fire job and nextDueAt commit with the job.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleFireHandler implements JobHandler
{
    /**
     * @var ScheduleFiring|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $firing;

    /**
     * @param ScheduleFiring|null $firing
     */
    public function __construct(?ScheduleFiring $firing = null)
    {
        $this->firing = $firing;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return ScheduleFireJobs::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $payload = $job->payload();
        $scheduleId = $payload['scheduleId'] ?? null;
        $slot = ScheduleSlot::parse($payload['slot'] ?? null);
        if (!is_string($scheduleId) || $scheduleId === '' || $slot === null) {
            throw new NonRetryableJobError('A schedule.fire job has a malformed payload.');
        }

        try {
            $this->firing()->fire($scheduleId, $slot);
        } catch (QueueCeilingReached $e) {
            // The job's transaction rolls back: nothing was queued and the schedule's cursor stays, so the retry
            // fires the same slot once the queue has room.
            throw new RetryableJobError($e->getMessage(), 0, $e);
        }
    }

    /**
     * @return ScheduleFiring
     */
    private function firing(): ScheduleFiring
    {
        if ($this->firing === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->firing = ScheduleFiring::onConnection($db, RuntimeConfig::fromSettings());
        }

        return $this->firing;
    }
}
