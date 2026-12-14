<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Workflows\ActorSteps;
use Gaia\Libraries\Workflows\ActorStepTimeouts;
use Gaia\Libraries\Workflows\QueuedStepResumer;

/**
 * Runs one of a 'Run agent' step's deadline timers (AgentStepTimers): reads the step id from the payload and hands the
 * deadline to ActorStepTimeouts inside the job's transaction, so the timeout and the resume it queues commit with the
 * job. The job's dueAt is the deadline, so it is not checked again here. Not found by handler discovery (the file
 * name does not end in Handler): each timer kind has its own subclass.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
abstract class AgentStepDeadlineTimer implements JobHandler
{
    /**
     * @var ActorStepTimeouts|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $timeouts;

    /**
     * @param ActorStepTimeouts|null $timeouts
     */
    public function __construct(?ActorStepTimeouts $timeouts = null)
    {
        $this->timeouts = $timeouts;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $stepId = $job->payload()['stepId'] ?? null;
        if (!is_string($stepId) || $stepId === '') {
            throw new NonRetryableJobError('A ' . $this->kind() . ' job needs a stepId.');
        }

        $this->expire($this->timeouts(), $stepId, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $job->payload());
    }

    /**
     * Applies this timer's deadline to the step.
     *
     * @param  ActorStepTimeouts  $timeouts
     * @param  string             $stepId
     * @param  \DateTimeImmutable $at
     * @param  array              $payload The job's payload.
     * @return void
     */
    abstract protected function expire(ActorStepTimeouts $timeouts, string $stepId, \DateTimeImmutable $at, array $payload): void;

    /**
     * @return ActorStepTimeouts
     */
    private function timeouts(): ActorStepTimeouts
    {
        if ($this->timeouts === null) {
            $this->timeouts = new ActorStepTimeouts(new ActorSteps(), new QueuedStepResumer());
        }

        return $this->timeouts;
    }
}
