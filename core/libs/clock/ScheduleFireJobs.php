<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * The `schedule.fire` job that is a schedule's next occurrence (Clock D-001): queued on the internal lane, due at the
 * slot, with the idempotency key `schedule:<id>:<slot ISO>`, so the job of a slot is found, and cancelled, from the
 * schedule's id and nextDueAt alone. Runs inside the caller's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleFireJobs
{
    public const KIND = 'schedule.fire';
    public const LANE = 'internal';

    /**
     * The slot as written in keys and payloads.
     */
    public const SLOT_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var string
     */
    private $lane;

    /**
     * @param JobQueue $jobs On the connection of the caller's transaction
     * @param string   $lane For tests; the internal lane otherwise
     */
    public function __construct(JobQueue $jobs, string $lane = self::LANE)
    {
        $this->jobs = $jobs;
        $this->lane = $lane;
    }

    /**
     * Queue the fire job of a slot; a live one with the same key is kept.
     *
     * @param  string             $scheduleId
     * @param  \DateTimeImmutable $slot
     * @return void
     */
    public function enqueue(string $scheduleId, \DateTimeImmutable $slot): void
    {
        $this->jobs->enqueue(new NewJob(
            $this->lane,
            self::KIND,
            ['scheduleId' => $scheduleId, 'slot' => self::slot($slot)],
            ['dueAt' => $slot, 'idempotencyKey' => self::key($scheduleId, $slot)]
        ));
    }

    /**
     * Cancel the live fire job of a slot, if there is one.
     *
     * @param  string             $scheduleId
     * @param  \DateTimeImmutable $slot
     * @return void
     */
    public function cancel(string $scheduleId, \DateTimeImmutable $slot): void
    {
        $this->jobs->cancelLive(self::key($scheduleId, $slot));
    }

    /**
     * @param  string             $scheduleId
     * @param  \DateTimeImmutable $slot
     * @return string
     */
    public static function key(string $scheduleId, \DateTimeImmutable $slot): string
    {
        return 'schedule:' . $scheduleId . ':' . self::slot($slot);
    }

    /**
     * @param  \DateTimeImmutable $slot
     * @return string The slot in UTC, ISO 8601 to the second
     */
    public static function slot(\DateTimeImmutable $slot): string
    {
        return $slot->setTimezone(new \DateTimeZone('UTC'))->format(self::SLOT_FORMAT);
    }
}
