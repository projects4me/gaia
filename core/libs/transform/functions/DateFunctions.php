<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

use Gaia\Libraries\Transform\Calendar;
use Gaia\Libraries\Transform\DateFormat;
use Gaia\Libraries\Transform\DateMath;
use Gaia\Libraries\Transform\FunctionCall;
use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\FunctionGroup;
use Gaia\Libraries\Transform\IsoDateTime;
use Gaia\Libraries\Transform\TimeZoneRules;
use Gaia\Libraries\Transform\TransformError;

/**
 * The date and time group (Transform doc §3, §4; Transform D-011, D-012):
 * parseDate, formatDate, addDuration, diff, startOf, endOf and toTimezone.
 * It reads the arguments, hands the arithmetic to DateMath and turns
 * failures into errors at the argument at fault.
 *
 * Every function takes the IANA timezone as an argument; nothing reads the
 * server's zone or clock. A datetime is read with its offset and written in
 * UTC (`YYYY-MM-DDTHH:mm:ss.SSSZ`), except by toTimezone. A date stands for
 * the first instant of that day in the given timezone wherever an instant is
 * needed; addDuration, startOf and endOf return a date for a date. Every
 * function gives null for a null argument.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform\Functions
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DateFunctions implements FunctionGroup
{
    /**
     * A value that is not an ISO date or datetime, text that does not match
     * its format, a local time in a DST gap, or a result outside the years
     * 0001 to 9999.
     */
    public const INVALID_DATE = 'invalid_date';

    /**
     * A format with a token outside the DateFormat set, or a parse format without a full date.
     */
    public const INVALID_FORMAT = 'invalid_format';

    /**
     * A timezone that is not an IANA name.
     */
    public const INVALID_TIMEZONE = 'invalid_timezone';

    /**
     * A duration that is not ISO 8601, or one with a time part added to a date.
     */
    public const INVALID_DURATION = 'invalid_duration';

    /**
     * A unit the function does not know, or a time unit for a date.
     */
    public const INVALID_UNIT = 'invalid_unit';

    /**
     * @return string
     */
    public function name(): string
    {
        return 'dates';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        $propagate = FunctionDefinition::NULL_PROPAGATE;

        return [
            new FunctionDefinition('parseDate', ['string', 'string', 'string'], 'datetime', $propagate, 2, [$this, 'parseDate']),
            new FunctionDefinition('formatDate', ['date|datetime', 'string', 'string'], 'string', $propagate, 2, [$this, 'formatDate']),
            new FunctionDefinition(
                'addDuration',
                ['date|datetime', 'string', 'string'],
                'date|datetime',
                $propagate,
                2,
                [$this, 'addDuration']
            ),
            new FunctionDefinition(
                'diff',
                ['date|datetime', 'date|datetime', 'string', 'string'],
                'integer',
                $propagate,
                3,
                [$this, 'diff']
            ),
            new FunctionDefinition('startOf', ['date|datetime', 'string', 'string'], 'date|datetime', $propagate, 2, [$this, 'startOf']),
            new FunctionDefinition('endOf', ['date|datetime', 'string', 'string'], 'date|datetime', $propagate, 2, [$this, 'endOf']),
            new FunctionDefinition('toTimezone', ['datetime', 'string'], 'datetime', $propagate, 1, [$this, 'toTimezone']),
        ];
    }

    /**
     * parseDate(text, format, timezone): the datetime the text names. Local
     * text is read in the timezone unless the format has XXX; a local time in
     * a DST gap is an error, one in an overlap is the earlier instant.
     *
     * @param FunctionCall $call
     * @return string
     */
    public function parseDate(FunctionCall $call): string
    {
        $format = $this->format($call, 1, true);
        $zone = $this->zone($call, 2);
        try {
            $fields = $format->parse($call->value(0));
        } catch (\UnexpectedValueException $exception) {
            throw $call->error(self::INVALID_DATE, sprintf('"%s" does not match the format: %s', $call->value(0), $exception->getMessage()), 0);
        }
        $offset = $fields['offset'];
        unset($fields['offset']);
        $instant = $offset === null ? $zone->instant($fields, true) : Calendar::toEpochMs($fields) - $offset * 1000;
        if ($instant === null) {
            throw $call->error(self::INVALID_DATE, sprintf('"%s" does not exist in %s (a DST gap)', $call->value(0), $call->value(2)), 0);
        }

        return $this->writeDateTime($call, $instant);
    }

    /**
     * formatDate(value, format, timezone): the value's local time in the timezone, written in the format.
     *
     * @param FunctionCall $call
     * @return string
     */
    public function formatDate(FunctionCall $call): string
    {
        $format = $this->format($call, 1, false);
        $zone = $this->zone($call, 2);
        $instant = $this->instant($call, 0, $zone);
        $local = $this->localInRange($call, $zone->local($instant));

        return $format->format($local, $zone->offsetAt($instant));
    }

    /**
     * addDuration(value, duration, timezone): see DateMath::add. A date takes
     * only years, months, weeks and days, and gives a date.
     *
     * @param FunctionCall $call
     * @return string
     */
    public function addDuration(FunctionCall $call): string
    {
        $duration = IsoDateTime::readDuration($call->value(1));
        if ($duration === null) {
            throw $call->error(self::INVALID_DURATION, sprintf('"%s" is not an ISO 8601 duration', $call->value(1)), 1);
        }
        $zone = $this->zone($call, 2);
        $date = IsoDateTime::readDate($call->value(0));
        if ($date !== null) {
            if ($duration['hours'] !== 0 || $duration['minutes'] !== 0 || $duration['seconds'] !== 0) {
                throw $call->error(self::INVALID_DURATION, 'A date has no time of day to add hours, minutes or seconds to', 1);
            }

            return $this->writeDate($call, DateMath::addCalendar($date, $duration));
        }

        return $this->writeDateTime($call, DateMath::add($this->instant($call, 0, $zone), $duration, $zone));
    }

    /**
     * diff(start, end, unit, timezone): the whole units from start to end (see DateMath::diff).
     *
     * @param FunctionCall $call
     * @return int
     */
    public function diff(FunctionCall $call): int
    {
        $unit = $this->unit($call, 2, DateMath::DIFF_UNITS);
        $zone = $this->zone($call, 3);

        return DateMath::diff($this->instant($call, 0, $zone), $this->instant($call, 1, $zone), $unit, $zone);
    }

    /**
     * startOf(value, unit, timezone): the first instant of the value's year,
     * month, ISO week (from Monday), day, hour, minute or second in the
     * timezone; for a date, the first day of its year, month or week.
     *
     * @param FunctionCall $call
     * @return string
     */
    public function startOf(FunctionCall $call): string
    {
        return $this->round($call, false);
    }

    /**
     * endOf(value, unit, timezone): the last millisecond of the period
     * startOf rounds to; for a date, the last day of its year, month or week.
     *
     * @param FunctionCall $call
     * @return string
     */
    public function endOf(FunctionCall $call): string
    {
        return $this->round($call, true);
    }

    /**
     * toTimezone(datetime, timezone): the same instant written with the
     * timezone's local time and offset, e.g. `2026-07-01T14:00:00.000+02:00`.
     *
     * @param FunctionCall $call
     * @return string
     */
    public function toTimezone(FunctionCall $call): string
    {
        $zone = $this->zone($call, 1);
        $instant = IsoDateTime::readDateTime($call->value(0));
        if ($instant === null) {
            throw $call->error(self::INVALID_DATE, sprintf('"%s" is not an ISO datetime with an offset', $call->value(0)), 0);
        }
        $local = $this->localInRange($call, $zone->local($instant));

        return IsoDateTime::writeLocal($local, $zone->offsetAt($instant));
    }

    /**
     * startOf or endOf.
     *
     * @param FunctionCall $call
     * @param bool         $end The period's end rather than its start
     * @return string
     */
    private function round(FunctionCall $call, bool $end): string
    {
        $unit = $this->unit($call, 1, DateMath::ROUND_UNITS);
        $zone = $this->zone($call, 2);
        $date = IsoDateTime::readDate($call->value(0));
        if ($date === null) {
            return $this->writeDateTime($call, DateMath::roundInstant($this->instant($call, 0, $zone), $unit, $zone, $end));
        }
        if (!in_array($unit, DateMath::DATE_UNITS, true)) {
            throw $call->error(self::INVALID_UNIT, sprintf('A date has no %s to round to', $unit), 1);
        }

        return $this->writeDate($call, DateMath::roundDate($date, $unit, $end));
    }

    /**
     * The instant of a date or datetime argument; a date is its first instant in the timezone.
     *
     * @param FunctionCall  $call
     * @param int           $index
     * @param TimeZoneRules $zone
     * @return int
     */
    private function instant(FunctionCall $call, int $index, TimeZoneRules $zone): int
    {
        $text = $call->value($index);
        $date = IsoDateTime::readDate($text);
        $instant = $date === null ? IsoDateTime::readDateTime($text) : $zone->instant($date);
        if ($instant === null) {
            throw $call->error(self::INVALID_DATE, sprintf('"%s" is not an ISO date or a datetime with an offset', $text), $index);
        }

        return $instant;
    }

    /**
     * @param FunctionCall $call
     * @param int          $index
     * @return TimeZoneRules
     */
    private function zone(FunctionCall $call, int $index): TimeZoneRules
    {
        $zone = TimeZoneRules::named($call->value($index));
        if ($zone === null) {
            throw $call->error(self::INVALID_TIMEZONE, sprintf('"%s" is not an IANA timezone', $call->value($index)), $index);
        }

        return $zone;
    }

    /**
     * @param FunctionCall $call
     * @param int          $index
     * @param bool         $forParsing The format must be able to read a full date
     * @return DateFormat
     */
    private function format(FunctionCall $call, int $index, bool $forParsing): DateFormat
    {
        try {
            return $forParsing ? DateFormat::forParsing($call->value($index)) : DateFormat::compile($call->value($index));
        } catch (\InvalidArgumentException $exception) {
            throw $call->error(self::INVALID_FORMAT, $exception->getMessage(), $index);
        }
    }

    /**
     * @param FunctionCall $call
     * @param int          $index
     * @param string[]     $units
     * @return string
     */
    private function unit(FunctionCall $call, int $index, array $units): string
    {
        $unit = $call->value($index);
        if (!in_array($unit, $units, true)) {
            throw $call->error(self::INVALID_UNIT, sprintf('"%s" is not one of %s', $unit, implode(', ', $units)), $index);
        }

        return $unit;
    }

    /**
     * Local fields to be written, refused when their year is outside 0001 to 9999.
     *
     * @param FunctionCall $call
     * @param array        $fields
     * @return array
     */
    private function localInRange(FunctionCall $call, array $fields): array
    {
        if (IsoDateTime::writeDate($fields) === null) {
            throw $this->outOfRange($call);
        }

        return $fields;
    }

    /**
     * @param FunctionCall $call
     * @param array        $fields
     * @return string
     */
    private function writeDate(FunctionCall $call, array $fields): string
    {
        return IsoDateTime::writeDate($fields) ?? throw $this->outOfRange($call);
    }

    /**
     * @param FunctionCall $call
     * @param int          $instant
     * @return string
     */
    private function writeDateTime(FunctionCall $call, int $instant): string
    {
        return IsoDateTime::writeDateTime($instant) ?? throw $this->outOfRange($call);
    }

    /**
     * @param FunctionCall $call
     * @return TransformError
     */
    private function outOfRange(FunctionCall $call): TransformError
    {
        return $call->error(self::INVALID_DATE, 'The result is outside the years 0001 to 9999');
    }
}
