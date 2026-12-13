<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Schedules;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * Queues the job that runs a recorded tick's handler (Schedules D-001): a tick only records the time, the durable
 * runtime's worker does the work. The idempotency key is <name>:<slot>, so a repeated slot queues nothing new.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Schedules
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleTickEnqueuer
{
    public const KIND = 'schedule.handler';
    public const LANE = 'bulk';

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
     * Must run inside an open transaction (the queue requires it).
     *
     * @param string             $name
     * @param \DateTimeImmutable $slot
     * @return array The job row
     */
    public function enqueue(string $name, \DateTimeImmutable $slot): array
    {
        $slotText = $slot->format(ScheduleSlot::STORAGE_FORMAT);

        return $this->queue->enqueue(new NewJob(
            self::LANE,
            self::KIND,
            ['name' => $name, 'slot' => $slot->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')],
            ['idempotencyKey' => $name . ':' . $slotText]
        ));
    }
}
