<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;

/**
 * A schedule's life (Clock D-001), inside the caller's transaction: define it (upsert by name), activate, pause and
 * disable it. An active schedule always has exactly one live `schedule.fire` job, due at its nextDueAt: activation
 * computes nextDueAt and queues it, pause and disable cancel it (nextDueAt null), and a new expression, interval or
 * timezone replaces it. The schedule row is locked first, so these never interleave with a fire of the schedule.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Schedules
{
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const DISABLED = 'disabled';

    /**
     * @var ScheduleStore
     */
    private $store;

    /**
     * @var ScheduleFireJobs
     */
    private $fireJobs;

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
     * @param ScheduleFireJobs $fireJobs On the same connection as the store
     * @param RuntimeConfig    $config
     * @param callable|null    $now      Returns the current \DateTimeImmutable; the system clock when null
     */
    public function __construct(
        ScheduleStore $store,
        ScheduleFireJobs $fireJobs,
        RuntimeConfig $config,
        ?callable $now = null
    ) {
        $this->store = $store;
        $this->fireJobs = $fireJobs;
        $this->config = $config;
        $this->now = $now ?? function () {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        };
    }

    /**
     * Schedules on a connection, with the configured runtime settings.
     *
     * @param  AdapterInterface $db
     * @param  RuntimeConfig    $config
     * @return self
     */
    public static function onConnection(AdapterInterface $db, RuntimeConfig $config): self
    {
        return new self(new ScheduleStore($db), new ScheduleFireJobs(new PostgresJobQueue($db, $config)), $config);
    }

    /**
     * Define a schedule by its name. A new one starts active; an existing one keeps its status, and when active and
     * its timing changed, its fire job is replaced by one for the new next occurrence.
     *
     * @param  array $definition See ScheduleDefinition
     * @return string The schedule's id
     * @throws \InvalidArgumentException When the definition is not valid, or the schedule never occurs
     * @throws \LogicException           When no transaction is open
     */
    public function upsert(array $definition): string
    {
        $this->store->requireTransaction();
        $definition = new ScheduleDefinition($definition, $this->config);

        $row = $this->store->lockByName($definition->name());
        if ($row === null) {
            $row = $this->store->insert($definition->columns(), self::PAUSED);
            $this->start($row['id'], $definition->occurrences());

            return $row['id'];
        }

        $this->store->updateDefinition($row['id'], $definition->columns());
        if ($row['status'] === self::ACTIVE && $definition->changesTimingOf($row)) {
            $this->cancelFireJob($row);
            $this->start($row['id'], $definition->occurrences());
        }

        return $row['id'];
    }

    /**
     * Activate a schedule from the first occurrence after now; an active one is left as it is, so no slot is
     * skipped.
     *
     * @param  string $name
     * @return void
     * @throws \InvalidArgumentException When no schedule has the name, or it never occurs
     * @throws \LogicException           When no transaction is open
     */
    public function activate(string $name): void
    {
        $row = $this->lock($name);
        if ($row['status'] === self::ACTIVE) {
            return;
        }
        $this->start($row['id'], ScheduleDefinition::occurrencesOf($row));
    }

    /**
     * Pause a schedule: cancel its fire job; activate resumes it from the next occurrence after then.
     *
     * @param  string $name
     * @return void
     * @throws \InvalidArgumentException When no schedule has the name
     * @throws \LogicException           When no transaction is open
     */
    public function pause(string $name): void
    {
        $this->stop($this->lock($name), self::PAUSED);
    }

    /**
     * Disable a schedule: cancel its fire job.
     *
     * @param  string $name
     * @return void
     * @throws \InvalidArgumentException When no schedule has the name
     * @throws \LogicException           When no transaction is open
     */
    public function disable(string $name): void
    {
        $this->stop($this->lock($name), self::DISABLED);
    }

    /**
     * @param  string $name
     * @return array The schedule row, locked
     */
    private function lock(string $name): array
    {
        $this->store->requireTransaction();
        $row = $this->store->lockByName($name);
        if ($row === null) {
            throw new \InvalidArgumentException("No schedule is named '{$name}'.");
        }

        return $row;
    }

    /**
     * Make the schedule active, due at its first occurrence after now, with that slot's fire job.
     *
     * @param  string              $id
     * @param  ScheduleOccurrences $occurrences
     * @return void
     */
    private function start(string $id, ScheduleOccurrences $occurrences): void
    {
        $next = $occurrences->nextAfter(($this->now)());
        if ($next === null) {
            throw new \InvalidArgumentException('The schedule never occurs.');
        }
        $this->store->setStatus($id, self::ACTIVE, $next);
        $this->fireJobs->enqueue($id, $next);
    }

    /**
     * @param  array  $row
     * @param  string $status
     * @return void
     */
    private function stop(array $row, string $status): void
    {
        $this->cancelFireJob($row);
        $this->store->setStatus($row['id'], $status, null);
    }

    /**
     * Cancel the fire job of the row's nextDueAt, the only live one an active schedule has.
     *
     * @param  array $row
     * @return void
     */
    private function cancelFireJob(array $row): void
    {
        $due = ScheduleStore::nextDueAt($row);
        if ($due !== null) {
            $this->fireJobs->cancel($row['id'], $due);
        }
    }
}
