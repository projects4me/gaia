<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Schedules;

/**
 * A tick's slot: the scheduled time cut to the schedule's interval (Schedules
 * D-001). Hermes sends it as an ISO 8601 date and time, for example
 * `2026-12-03T10:00:00Z` or `2026-12-03T10:00:00.000Z`; a time without an
 * offset is read as UTC. A slot is on its interval when it is a whole
 * multiple of the interval since the Unix epoch, to the second.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Schedules
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleSlot
{
    /**
     * How a slot is stored: UTC, to the second.
     */
    public const STORAGE_FORMAT = 'Y-m-d H:i:s';

    /**
     * The date and time forms a slot may be sent in.
     */
    private const PATTERN = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})?$/D';

    /**
     * The slot as a UTC date and time, or null when the value is not a valid
     * ISO 8601 date and time.
     *
     * @param  mixed $value
     * @return \DateTimeImmutable|null
     */
    public static function parse($value)
    {
        if (!is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            return null;
        }

        $utc = new \DateTimeZone('UTC');
        try {
            $slot = new \DateTimeImmutable($value, $utc);
        } catch (\Exception $e) {
            return null;
        }
        if (self::dateRolledOver($value)) {
            return null;
        }

        return $slot->setTimezone($utc);
    }

    /**
     * Whether the slot is a whole multiple of the interval since the Unix
     * epoch, with no fraction of a second.
     *
     * @param  \DateTimeImmutable $slot
     * @param  int                $interval seconds
     * @return bool
     */
    public static function isOnInterval(\DateTimeImmutable $slot, $interval)
    {
        return (int) $slot->format('u') === 0 && $slot->getTimestamp() % (int) $interval === 0;
    }

    /**
     * Whether PHP read an impossible date (2026-02-30) as a later one.
     *
     * @param  string $value
     * @return bool
     */
    private static function dateRolledOver($value)
    {
        [$year, $month, $day] = array_map('intval', explode('-', substr($value, 0, 10)));
        [$hour, $minute, $second] = array_map('intval', explode(':', substr($value, 11, 8)));

        return !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59;
    }
}
