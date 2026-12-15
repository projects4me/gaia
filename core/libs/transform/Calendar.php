<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * Proleptic Gregorian calendar arithmetic in whole integers (Transform D-011):
 * the conversions between epoch milliseconds and calendar fields that the
 * date functions build on. No timezone and no PHP date parsing are involved,
 * so the JavaScript library can do the same steps with the same results.
 *
 * Fields are `['year', 'month', 'day', 'hour', 'minute', 'second', 'millisecond']`,
 * all integers; `weekday` (1 Monday to 7 Sunday) is added when reading.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class Calendar
{
    /**
     * Milliseconds in a day.
     */
    public const DAY_MS = 86400000;

    /**
     * The earliest and latest years a date value may have (four-digit ISO years).
     */
    public const MIN_YEAR = 1;
    public const MAX_YEAR = 9999;

    /**
     * @param int $year
     * @return bool
     */
    public static function isLeapYear(int $year): bool
    {
        return ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;
    }

    /**
     * @param int $year
     * @param int $month 1 to 12
     * @return int
     */
    public static function daysInMonth(int $year, int $month): int
    {
        if ($month === 2) {
            return self::isLeapYear($year) ? 29 : 28;
        }

        return in_array($month, [4, 6, 9, 11], true) ? 30 : 31;
    }

    /**
     * @param int $year
     * @param int $month
     * @param int $day
     * @return bool Whether the date exists and its year is within MIN_YEAR and MAX_YEAR
     */
    public static function isValidDate(int $year, int $month, int $day): bool
    {
        return $year >= self::MIN_YEAR && $year <= self::MAX_YEAR && $month >= 1 && $month <= 12
            && $day >= 1 && $day <= self::daysInMonth($year, $month);
    }

    /**
     * Days since 1970-01-01 (Howard Hinnant's days_from_civil).
     *
     * @param int $year
     * @param int $month
     * @param int $day
     * @return int
     */
    public static function daysFromCivil(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = self::floorDiv($year, 400);
        $yearOfEra = $year - $era * 400;
        $dayOfYear = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $dayOfEra = $yearOfEra * 365 + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100) + $dayOfYear;

        return $era * 146097 + $dayOfEra - 719468;
    }

    /**
     * The date a count of days since 1970-01-01 falls on (civil_from_days).
     *
     * @param int $days
     * @return int[] [year, month, day]
     */
    public static function civilFromDays(int $days): array
    {
        $days += 719468;
        $era = self::floorDiv($days, 146097);
        $dayOfEra = $days - $era * 146097;
        $yearOfEra = intdiv($dayOfEra - intdiv($dayOfEra, 1460) + intdiv($dayOfEra, 36524) - intdiv($dayOfEra, 146096), 365);
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100));
        $monthIndex = intdiv(5 * $dayOfYear + 2, 153);
        $day = $dayOfYear - intdiv(153 * $monthIndex + 2, 5) + 1;
        $month = $monthIndex < 10 ? $monthIndex + 3 : $monthIndex - 9;

        return [$yearOfEra + $era * 400 + ($month <= 2 ? 1 : 0), $month, $day];
    }

    /**
     * @param int $days Days since 1970-01-01
     * @return int 1 Monday to 7 Sunday (1970-01-01 was a Thursday)
     */
    public static function weekday(int $days): int
    {
        return self::floorMod($days + 3, 7) + 1;
    }

    /**
     * Fields read as UTC, to epoch milliseconds. Missing time fields are 0.
     *
     * @param array $fields
     * @return int
     */
    public static function toEpochMs(array $fields): int
    {
        $days = self::daysFromCivil($fields['year'], $fields['month'], $fields['day']);
        $time = ((($fields['hour'] ?? 0) * 60 + ($fields['minute'] ?? 0)) * 60 + ($fields['second'] ?? 0)) * 1000
            + ($fields['millisecond'] ?? 0);

        return $days * self::DAY_MS + $time;
    }

    /**
     * Epoch milliseconds to UTC fields, with `weekday`.
     *
     * @param int $epochMs
     * @return array
     */
    public static function fromEpochMs(int $epochMs): array
    {
        $days = self::floorDiv($epochMs, self::DAY_MS);
        $time = $epochMs - $days * self::DAY_MS;
        [$year, $month, $day] = self::civilFromDays($days);

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'hour' => intdiv($time, 3600000),
            'minute' => intdiv($time, 60000) % 60,
            'second' => intdiv($time, 1000) % 60,
            'millisecond' => $time % 1000,
            'weekday' => self::weekday($days),
        ];
    }

    /**
     * Add calendar months, keeping the day unless the month is shorter (31 January + 1 month is 28 or 29 February).
     *
     * @param array $fields
     * @param int   $months May be negative
     * @return array
     */
    public static function addMonths(array $fields, int $months): array
    {
        $index = $fields['year'] * 12 + ($fields['month'] - 1) + $months;
        $fields['year'] = self::floorDiv($index, 12);
        $fields['month'] = $index - $fields['year'] * 12 + 1;
        $fields['day'] = min($fields['day'], self::daysInMonth($fields['year'], $fields['month']));

        return $fields;
    }

    /**
     * Add calendar days, keeping the time fields.
     *
     * @param array $fields
     * @param int   $days May be negative
     * @return array
     */
    public static function addDays(array $fields, int $days): array
    {
        [$fields['year'], $fields['month'], $fields['day']] = self::civilFromDays(
            self::daysFromCivil($fields['year'], $fields['month'], $fields['day']) + $days
        );

        return $fields;
    }

    /**
     * @param int $dividend
     * @param int $divisor A positive divisor
     * @return int The quotient rounded towards negative infinity
     */
    public static function floorDiv(int $dividend, int $divisor): int
    {
        $quotient = intdiv($dividend, $divisor);

        return ($dividend % $divisor !== 0 && ($dividend < 0) !== ($divisor < 0)) ? $quotient - 1 : $quotient;
    }

    /**
     * @param int $dividend
     * @param int $divisor A positive divisor
     * @return int The remainder with the divisor's sign
     */
    public static function floorMod(int $dividend, int $divisor): int
    {
        return $dividend - self::floorDiv($dividend, $divisor) * $divisor;
    }
}
