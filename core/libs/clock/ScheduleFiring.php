<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Fires one slot of a schedule (Clock D-001, D-002), inside the `schedule.fire` job's transaction: applies the
 * misfire policy, queues one work job per slot to run (the schedule's job kind, lane and payload plus `slot`,
 * idempotency key `<name>:<slot>`), then queues the next slot's fire job and moves nextDueAt to it. All of it commits
 * with the fire job or not at all, so the schedule cannot stop renewing. A schedule that is gone, not active, or
 * already past this slot (a repeated or stale fire) is left alone.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleFiring
{
    /**
     * @var ScheduleStore
     */
    private $store;

    /**
     * @var ScheduleFireJobs
     */
    private $fireJobs;

    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @var callable
     */
    private $now;

    /**
     * @param ScheduleStore    $store
     * @param ScheduleFireJobs $fireJobs
     * @param JobQueue         $jobs     Where the work jobs are queued; all three on the job's connection
     * @param RuntimeConfig    $config   For the fire_all cap
     * @param callable|null    $now      Returns the current \DateTimeImmutable; the system clock when null
     */
    public function __construct(
        ScheduleStore $store,
        ScheduleFireJobs $fireJobs,
        JobQueue $jobs,
        RuntimeConfig $config,
        ?callable $now = null
    ) {
        $this->store = $store;
        $this->fireJobs = $fireJobs;
        $this->jobs = $jobs;
        $this->config = $config;
        $this->now = $now ?? function () {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        };
    }

    /**
     * Firing on a connection, with the configured runtime settings.
     *
     * @param  AdapterInterface $db
     * @param  RuntimeConfig    $config
     * @return self
     */
    public static function onConnection(AdapterInterface $db, RuntimeConfig $config): self
    {
        $jobs = new PostgresJobQueue($db, $config);

        return new self(new ScheduleStore($db), new ScheduleFireJobs($jobs), $jobs, $config);
    }

    /**
     * @param  string             $scheduleId
     * @param  \DateTimeImmutable $slot       The slot the fire job was queued for
     * @return \DateTimeImmutable[] The slots whose work was queued; none when the schedule was left alone
     * @throws \LogicException When no transaction is open
     */
    public function fire(string $scheduleId, \DateTimeImmutable $slot): array
    {
        $this->store->requireTransaction();
        $row = $this->store->lockById($scheduleId);
        if ($row === null || $row['status'] !== Schedules::ACTIVE) {
            return [];
        }
        $due = ScheduleStore::nextDueAt($row);
        if ($due === null || $due->getTimestamp() !== $slot->getTimestamp()) {
            return [];
        }

        $plan = MisfirePolicy::plan(
            ScheduleDefinition::occurrencesOf($row),
            $slot,
            ($this->now)(),
            $row['misfirePolicy'],
            $this->config->misfireFireAllMax()
        );
        $payload = json_decode((string) $row['payload'], true);
        $payload = is_array($payload) ? $payload : [];
        foreach ($plan['run'] as $run) {
            $at = ScheduleFireJobs::slot($run);
            $this->jobs->enqueue(new NewJob(
                $row['lane'],
                $row['jobKind'],
                array_merge($payload, ['slot' => $at]),
                ['idempotencyKey' => $row['name'] . ':' . $at]
            ));
        }

        if ($plan['next'] !== null) {
            $this->fireJobs->enqueue($scheduleId, $plan['next']);
        }
        $this->store->setNextDueAt($scheduleId, $plan['next']);

        return $plan['run'];
    }
}
