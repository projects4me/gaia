<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\OutboxWriter;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Gaia\Libraries\Workflows\ScheduleTriggerEvents;
use Gaia\Libraries\Workflows\WorkflowSchedules;

/**
 * Runs the `workflow.schedule.start` jobs a workflow schedule queues for each slot (Clock D-005): hands the payload's
 * workflow, node and slot to ScheduleTriggerEvents inside the job's transaction, so the outbox rows commit with the job.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowScheduleStartHandler implements JobHandler
{
    /**
     * @var ScheduleTriggerEvents|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $events;

    /**
     * @param ScheduleTriggerEvents|null $events
     */
    public function __construct(?ScheduleTriggerEvents $events = null)
    {
        $this->events = $events;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return WorkflowSchedules::JOB_KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $payload = $job->payload();
        $workflowId = $payload['workflowId'] ?? null;
        $nodeId = $payload['nodeId'] ?? null;
        $slot = ScheduleSlot::parse($payload['slot'] ?? null);
        if (!self::isId($workflowId) || !self::isId($nodeId) || $slot === null) {
            throw new NonRetryableJobError('A workflow.schedule.start job has a malformed payload.');
        }

        $this->events()->raise($workflowId, $nodeId, $slot);
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private static function isId($value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * @return ScheduleTriggerEvents
     */
    private function events(): ScheduleTriggerEvents
    {
        if ($this->events === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->events = new ScheduleTriggerEvents(
                new OutboxWriter($db),
                Schedules::onConnection($db, RuntimeConfig::fromSettings())
            );
        }

        return $this->events;
    }
}
