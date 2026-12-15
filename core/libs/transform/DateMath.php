<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * Date arithmetic in a timezone (Transform D-011): adding a duration, counting
 * whole units between two instants and rounding to the start or end of a
 * period. It takes and returns plain values (epoch milliseconds, calendar
 * fields, IsoDateTime::readDuration() parts) and knows nothing of function
 * arguments or errors; the JavaScript library mirrors it step by step.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class DateMath
{
    /**
     * The units diff counts in.
     */
    public const DIFF_UNITS = ['year', 'month', 'week', 'day', 'hour', 'minute', 'second', 'millisecond'];

    /**
     * The periods startOf and endOf round to.
     */
    public const ROUND_UNITS = ['year', 'month', 'week', 'day', 'hour', 'minute', 'second'];

    /**
     * The units a date (with no time of day) can be rounded to.
     */
    public const DATE_UNITS = ['year', 'month', 'week', 'day'];

    /**
     * Units counted on the local calendar: the duration part they step by and how many of it make one unit.
     */
    private const CALENDAR_UNITS = [
        'year' => ['months', 12],
        'month' => ['months', 1],
        'week' => ['days', 7],
        'day' => ['days', 1],
    ];

    /**
     * Units counted as elapsed time, with their length in milliseconds.
     */
    private const ELAPSED_UNITS = [
        'hour' => 3600000,
        'minute' => 60000,
        'second' => 1000,
        'millisecond' => 1,
    ];

    /**
     * The fields each calendar period resets.
     */
    private const RESET_FIELDS = [
        'year' => ['month', 'day', 'hour', 'minute', 'second', 'millisecond'],
        'month' => ['day', 'hour', 'minute', 'second', 'millisecond'],
        'week' => ['hour', 'minute', 'second', 'millisecond'],
        'day' => ['hour', 'minute', 'second', 'millisecond'],
    ];

    /**
     * An instant plus a duration: years and months first (the day kept unless
     * the month is shorter), then weeks and days on the local calendar, then
     * hours, minutes and seconds as elapsed time.
     *
     * @param int           $instant  Epoch milliseconds
     * @param array         $duration IsoDateTime::readDuration() parts
     * @param TimeZoneRules $zone
     * @return int
     */
    public static function add(int $instant, array $duration, TimeZoneRules $zone): int
    {
        if ($duration['years'] !== 0 || $duration['months'] !== 0 || $duration['weeks'] !== 0 || $duration['days'] !== 0) {
            $instant = $zone->instant(self::addCalendar($zone->local($instant), $duration));
        }

        return $instant + (($duration['hours'] * 60 + $duration['minutes']) * 60 + $duration['seconds']) * 1000;
    }

    /**
     * @param array $fields   Calendar fields
     * @param array $duration IsoDateTime::readDuration() parts
     * @return array The fields moved by the duration's years, months, weeks and days
     */
    public static function addCalendar(array $fields, array $duration): array
    {
        $fields = Calendar::addMonths($fields, $duration['years'] * 12 + $duration['months']);

        return Calendar::addDays($fields, $duration['weeks'] * 7 + $duration['days']);
    }

    /**
     * The whole units from start to end, negative when end is earlier. Hours
     * and smaller count elapsed time; days, weeks, months and years count the
     * largest n for which add(start, n units) does not pass end.
     *
     * @param int           $start Epoch milliseconds
     * @param int           $end   Epoch milliseconds
     * @param string        $unit  One of DIFF_UNITS
     * @param TimeZoneRules $zone
     * @return int
     */
    public static function diff(int $start, int $end, string $unit, TimeZoneRules $zone): int
    {
        if (isset(self::ELAPSED_UNITS[$unit])) {
            return intdiv($end - $start, self::ELAPSED_UNITS[$unit]);
        }
        [$part, $size] = self::CALENDAR_UNITS[$unit];
        $from = $zone->local($start);
        $to = $zone->local($end);
        $count = $part === 'months'
            ? ($to['year'] - $from['year']) * 12 + $to['month'] - $from['month']
            : Calendar::daysFromCivil($to['year'], $to['month'], $to['day'])
                - Calendar::daysFromCivil($from['year'], $from['month'], $from['day']);
        $reached = self::add($start, self::duration([$part => $count]), $zone);
        if ($end >= $start && $reached > $end) {
            $count--;
        } elseif ($end < $start && $reached < $end) {
            $count++;
        }

        return intdiv($count, $size);
    }

    /**
     * The first or last day of a date's year, month or ISO week (from Monday).
     *
     * @param array  $date Calendar fields
     * @param string $unit One of DATE_UNITS
     * @param bool   $end  The period's last day rather than its first
     * @return array
     */
    public static function roundDate(array $date, string $unit, bool $end): array
    {
        $first = self::periodStart($date, $unit);

        return $end ? Calendar::addDays(self::nextPeriod($first, $unit), -1) : $first;
    }

    /**
     * The first or last millisecond of an instant's year, month, ISO week,
     * day, hour, minute or second in the zone. Hours and smaller round the
     * elapsed time, so an hour in a DST overlap keeps its own offset; the
     * end is the next period's start minus one millisecond.
     *
     * @param int           $instant Epoch milliseconds
     * @param string        $unit    One of ROUND_UNITS
     * @param TimeZoneRules $zone
     * @param bool          $end     The period's last millisecond rather than its first
     * @return int
     */
    public static function roundInstant(int $instant, string $unit, TimeZoneRules $zone, bool $end): int
    {
        if (isset(self::ELAPSED_UNITS[$unit])) {
            $length = self::ELAPSED_UNITS[$unit];
            $first = $instant - Calendar::floorMod($instant + $zone->offsetAt($instant) * 1000, $length);

            return $end ? $first + $length - 1 : $first;
        }
        $first = self::periodStart($zone->local($instant), $unit);

        return $end ? $zone->instant(self::nextPeriod($first, $unit)) - 1 : $zone->instant($first);
    }

    /**
     * @param array  $fields Local fields
     * @param string $unit   A RESET_FIELDS key
     * @return array The fields of the period's first instant
     */
    private static function periodStart(array $fields, string $unit): array
    {
        foreach (self::RESET_FIELDS[$unit] as $field) {
            $fields[$field] = in_array($field, ['month', 'day'], true) ? 1 : 0;
        }
        if ($unit === 'week') {
            $weekday = Calendar::weekday(Calendar::daysFromCivil($fields['year'], $fields['month'], $fields['day']));
            $fields = Calendar::addDays($fields, 1 - $weekday);
        }
        unset($fields['weekday']);

        return $fields;
    }

    /**
     * @param array  $first The fields of a period's first instant
     * @param string $unit  A RESET_FIELDS key
     * @return array The fields of the next period's first instant
     */
    private static function nextPeriod(array $first, string $unit): array
    {
        return self::addCalendar($first, self::duration([$unit . 's' => 1]));
    }

    /**
     * @param array<string, int> $parts Some IsoDateTime::DURATION_PARTS
     * @return array<string, int> Every part, zero where not given
     */
    private static function duration(array $parts): array
    {
        return $parts + array_fill_keys(IsoDateTime::DURATION_PARTS, 0);
    }
}
