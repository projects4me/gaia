<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Schedules\ScheduleDispatcher;
use Gaia\Libraries\Schedules\ScheduleRegistry;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Gaia\Libraries\Schedules\ScheduleTickEnqueuer;
use Gaia\MVC\Models\Scheduletick;

/**
 * Runs the job of kind schedule.handler (Schedules D-001, Runtime D-004): looks up the handler the registry names for
 * the tick's schedule, runs it within the job's time budget and records done or failed on the tick. A failing schedule
 * handler is recorded, not retried: the next tick catches up.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleTickHandler implements JobHandler
{
    /**
     * @var ScheduleDispatcher|null
     */
    private $dispatcher;

    /**
     * @param ScheduleDispatcher|null $dispatcher For tests; null builds it from the registry; a handler stops at the job's time budget or the configured deadline, the sooner
     */
    public function __construct(?ScheduleDispatcher $dispatcher = null)
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return ScheduleTickEnqueuer::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $payload = $job->payload();
        $name = (string) ($payload['name'] ?? '');
        $slot = ScheduleSlot::parse((string) ($payload['slot'] ?? ''));
        if ($name === '' || $slot === null) {
            throw new NonRetryableJobError('A schedule tick job has a malformed payload.');
        }

        $tick = Scheduletick::findFirst([
            'conditions' => 'name = :name: AND slot = :slot:',
            'bind' => ['name' => $name, 'slot' => $slot->format(ScheduleSlot::STORAGE_FORMAT)],
        ]);
        if (!$tick) {
            throw new NonRetryableJobError('The schedule tick of a job no longer exists.');
        }

        $tick->status = $this->dispatcher()->dispatch($name, $slot);
        if ($tick->save() === false) {
            throw new \RuntimeException('The outcome of a schedule tick could not be recorded.');
        }
    }

    /**
     * @return ScheduleDispatcher
     */
    private function dispatcher(): ScheduleDispatcher
    {
        if ($this->dispatcher === null) {
            global $settings;
            $budget = RuntimeConfig::fromSettings()->timeBudgetSeconds(ScheduleTickEnqueuer::KIND);
            $seconds = min($budget, (int) ($settings->schedules->handlerDeadlineSeconds ?? $budget));
            $this->dispatcher = new ScheduleDispatcher(new ScheduleRegistry(), $seconds);
        }

        return $this->dispatcher;
    }
}
