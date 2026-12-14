<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

/**
 * Declares the schedules one owner type should have (Clock D-001, D-005): ScheduleSync brings the stored schedules of
 * that owner type in line with the list when a worker starts. The system registry is one source; workflow schedule
 * triggers are another.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ScheduleSource
{
    /**
     * @return string One of ScheduleDefinition::OWNER_TYPES
     */
    public function ownerType(): string;

    /**
     * @return array Definitions keyed by schedule name (see ScheduleDefinition; ScheduleSync sets the owner type)
     */
    public function declared(): array;
}
