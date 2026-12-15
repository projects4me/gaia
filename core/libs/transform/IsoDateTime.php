<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * The ISO 8601 text of the language's date values (Transform doc §3,
 * Transform D-011), read strictly and written in one canonical form:
 *
 * - a date is `YYYY-MM-DD`;
 * - a datetime is `YYYY-MM-DDTHH:mm:ss`, an optional fraction of 1 to 9
 *   digits (kept to the millisecond, the rest dropped) and `Z` or `±HH:MM`;
 *   it is written in UTC as `YYYY-MM-DDTHH:mm:ss.SSSZ`, as JavaScript's
 *   `toISOString()` writes it;
 * - a duration is `P[nY][nM][nW][nD][T[nH][nM][nS]]` with whole numbers,
 *   at least one part, and an optional leading `-` that negates every part.
 *
 * Years are 0001 to 9999. Nothing else is accepted: no space for `T`, no
 * lower case, no offset without a colon, no day 31 in a 30-day month.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class IsoDateTime
{
    /**
     * The duration part names, in the order the text writes them.
     */
    public const DURATION_PARTS = ['years', 'months', 'weeks', 'days', 'hours', 'minutes', 'seconds'];

    /**
     * @param string $text
     * @return array|null The date's fields (year, month, day), or null when the text is not an ISO date
     */
    public static function readDate(string $text): ?array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $match) !== 1) {
            return null;
        }
        [$year, $month, $day] = [(int) $match[1], (int) $match[2], (int) $match[3]];

        return Calendar::isValidDate($year, $month, $day) ? ['year' => $year, 'month' => $month, 'day' => $day] : null;
    }

    /**
     * @param string $text
     * @return int|null The datetime's epoch milliseconds, or null when the text is not an ISO datetime with an offset
     */
    public static function readDateTime(string $text): ?int
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(?:Z|([+-])(\d{2}):(\d{2}))$/D';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }
        $date = self::readDate(substr($text, 0, 10));
        [$hour, $minute, $second] = [(int) $match[4], (int) $match[5], (int) $match[6]];
        $offsetHours = (int) ($match[9] ?? 0);
        $offsetMinutes = (int) ($match[10] ?? 0);
        if ($date === null || $hour > 23 || $minute > 59 || $second > 59 || $offsetHours > 23 || $offsetMinutes > 59) {
            return null;
        }
        $fields = $date + [
            'hour' => $hour,
            'minute' => $minute,
            'second' => $second,
            'millisecond' => (int) substr(str_pad($match[7] ?? '', 3, '0'), 0, 3),
        ];
        $offset = ($offsetHours * 60 + $offsetMinutes) * 60000 * (($match[8] ?? '+') === '-' ? -1 : 1);

        return Calendar::toEpochMs($fields) - $offset;
    }

    /**
     * @param array $fields year, month, day
     * @return string|null `YYYY-MM-DD`, or null when the year is outside 0001 to 9999
     */
    public static function writeDate(array $fields): ?string
    {
        if ($fields['year'] < Calendar::MIN_YEAR || $fields['year'] > Calendar::MAX_YEAR) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $fields['year'], $fields['month'], $fields['day']);
    }

    /**
     * @param int $epochMs
     * @return string|null `YYYY-MM-DDTHH:mm:ss.SSSZ`, or null when the year is outside 0001 to 9999
     */
    public static function writeDateTime(int $epochMs): ?string
    {
        return self::writeLocal(Calendar::fromEpochMs($epochMs), 0);
    }

    /**
     * @param array $fields Local fields
     * @param int   $offset Their offset from UTC in seconds
     * @return string|null `YYYY-MM-DDTHH:mm:ss.SSS` and `Z` or `±HH:MM`, or null when the year is out of range
     */
    public static function writeLocal(array $fields, int $offset): ?string
    {
        $date = self::writeDate($fields);
        if ($date === null) {
            return null;
        }

        return sprintf(
            '%sT%02d:%02d:%02d.%03d%s',
            $date,
            $fields['hour'],
            $fields['minute'],
            $fields['second'],
            $fields['millisecond'],
            self::writeOffset($offset)
        );
    }

    /**
     * @param int $offset Seconds from UTC
     * @return string `Z` for zero, otherwise `±HH:MM` (the offset is whole minutes)
     */
    public static function writeOffset(int $offset): string
    {
        if (intdiv($offset, 60) === 0) {
            return 'Z';
        }
        $minutes = intdiv(abs($offset), 60);

        return sprintf('%s%02d:%02d', $offset < 0 ? '-' : '+', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * @param string $text
     * @return array<string, int>|null Every DURATION_PARTS name to its signed value, or null when the text is not an ISO duration
     */
    public static function readDuration(string $text): ?array
    {
        $pattern = '/^(-)?P(?:(\d{1,6})Y)?(?:(\d{1,6})M)?(?:(\d{1,6})W)?(?:(\d{1,7})D)?'
            . '(?:T(?:(\d{1,8})H)?(?:(\d{1,10})M)?(?:(\d{1,12})S)?)?$/D';
        if (preg_match($pattern, $text, $match) !== 1 || substr($text, -1) === 'T' || preg_match('/\d/', $text) !== 1) {
            return null;
        }
        $sign = ($match[1] ?? '') === '-' ? -1 : 1;
        $parts = [];
        foreach (self::DURATION_PARTS as $index => $name) {
            $parts[$name] = $sign * (int) ($match[$index + 2] ?? 0);
        }

        return $parts;
    }
}
