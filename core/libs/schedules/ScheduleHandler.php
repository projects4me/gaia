<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Schedules;

/**
 * The work a named schedule runs when its tick is recorded (Schedules D-001).
 * Gaia stays stateless: a handler does a bounded amount of work and stops
 * cleanly at the deadline, the next tick continues.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Schedules
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ScheduleHandler
{
    /**
     * Runs one tick's work.
     *
     * @param  \DateTimeImmutable $slot     the tick's slot, in UTC
     * @param  \DateTimeImmutable $deadline when the handler must have stopped
     * @return array short result as counts, e.g. ['thinned' => 12]
     */
    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array;
}
