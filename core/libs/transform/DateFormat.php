<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * A date pattern from a fixed subset of LDML tokens (Transform D-012), used by
 * formatDate and parseDate. Locale-free, so PHP and JavaScript write and read
 * the same text:
 *
 * | Token | Field                | Written as            |
 * |-------|----------------------|-----------------------|
 * | yyyy  | year                 | 4 digits              |
 * | MM    | month                | 2 digits              |
 * | MMM   | month                | Jan ... Dec           |
 * | dd    | day                  | 2 digits              |
 * | EEE   | weekday              | Mon ... Sun           |
 * | HH    | hour (00-23)         | 2 digits              |
 * | mm    | minute               | 2 digits              |
 * | ss    | second               | 2 digits              |
 * | SSS   | millisecond          | 3 digits              |
 * | XXX   | offset               | `Z` or `±HH:MM`       |
 *
 * Any other run of ASCII letters (`yy`, `M`, `hh`, `a`, `T`) is refused; text
 * in single quotes is literal (`''` is one quote, inside quotes or out), and
 * every other character is literal. Parsing is strict: each token reads
 * exactly its width, names match case-sensitively, the whole text must be
 * read, the date must exist and a weekday must be the date's.
 *
 * `compile()` and `forParsing()` throw \InvalidArgumentException for a bad
 * pattern; `parse()` throws \UnexpectedValueException for text that does not
 * match it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class DateFormat
{
    /**
     * Month abbreviations, January first.
     */
    public const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * Weekday abbreviations, Monday first (ISO weekday 1).
     */
    public const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /**
     * Each token's field.
     */
    private const TOKENS = [
        'yyyy' => 'year',
        'MM' => 'month',
        'MMM' => 'month',
        'dd' => 'day',
        'EEE' => 'weekday',
        'HH' => 'hour',
        'mm' => 'minute',
        'ss' => 'second',
        'SSS' => 'millisecond',
        'XXX' => 'offset',
    ];

    /**
     * Each numeric token's width and largest value.
     */
    private const NUMBERS = [
        'yyyy' => [4, 9999],
        'MM' => [2, 12],
        'dd' => [2, 31],
        'HH' => [2, 23],
        'mm' => [2, 59],
        'ss' => [2, 59],
        'SSS' => [3, 999],
    ];

    /**
     * @var array<int, array{0: string, 1: string}> [kind, text]: kind `token` or `literal`
     */
    private $parts;

    /**
     * @param array $parts
     */
    private function __construct(array $parts)
    {
        $this->parts = $parts;
    }

    /**
     * @param string $pattern
     * @return DateFormat
     * @throws \InvalidArgumentException When the pattern has an unknown token or an unclosed quote
     */
    public static function compile(string $pattern): DateFormat
    {
        $parts = [];
        $length = strlen($pattern);
        $index = 0;
        while ($index < $length) {
            $char = $pattern[$index];
            if (ctype_alpha($char)) {
                $run = strspn($pattern, $char, $index);
                $token = substr($pattern, $index, $run);
                if (!isset(self::TOKENS[$token])) {
                    throw new \InvalidArgumentException(sprintf('"%s" is not a date format token', $token));
                }
                $parts[] = ['token', $token];
                $index += $run;
            } elseif ($char === "'") {
                [$literal, $index] = self::quoted($pattern, $index);
                $parts[] = ['literal', $literal];
            } else {
                $parts[] = ['literal', $char];
                $index++;
            }
        }

        return new self($parts);
    }

    /**
     * A pattern parseDate can read: it names the year, the month and the day, and no field twice.
     *
     * @param string $pattern
     * @return DateFormat
     * @throws \InvalidArgumentException
     */
    public static function forParsing(string $pattern): DateFormat
    {
        $format = self::compile($pattern);
        $fields = [];
        foreach ($format->parts as [$kind, $text]) {
            if ($kind !== 'token') {
                continue;
            }
            $field = self::TOKENS[$text];
            if (isset($fields[$field])) {
                throw new \InvalidArgumentException(sprintf('A parse format names the %s twice', $field));
            }
            $fields[$field] = true;
        }
        if (!isset($fields['year'], $fields['month'], $fields['day'])) {
            throw new \InvalidArgumentException('A parse format needs the year (yyyy), month (MM or MMM) and day (dd)');
        }

        return $format;
    }

    /**
     * @param array $fields Local fields with `weekday`
     * @param int   $offset Their offset from UTC in seconds
     * @return string
     */
    public function format(array $fields, int $offset): string
    {
        $out = '';
        foreach ($this->parts as [$kind, $text]) {
            if ($kind === 'literal') {
                $out .= $text;
            } elseif ($text === 'MMM') {
                $out .= self::MONTHS[$fields['month'] - 1];
            } elseif ($text === 'EEE') {
                $out .= self::WEEKDAYS[$fields['weekday'] - 1];
            } elseif ($text === 'XXX') {
                $out .= IsoDateTime::writeOffset($offset);
            } else {
                $out .= str_pad((string) $fields[self::TOKENS[$text]], self::NUMBERS[$text][0], '0', STR_PAD_LEFT);
            }
        }

        return $out;
    }

    /**
     * Read text written in this pattern.
     *
     * @param string $text
     * @return array Fields year, month, day, hour, minute, second, millisecond (time fields default to 0) and
     *               `offset`: seconds from UTC, or null when the pattern has no XXX
     * @throws \UnexpectedValueException When the text does not match the pattern or names a date that does not exist
     */
    public function parse(string $text): array
    {
        $fields = ['hour' => 0, 'minute' => 0, 'second' => 0, 'millisecond' => 0, 'offset' => null];
        $position = 0;
        foreach ($this->parts as [$kind, $part]) {
            if ($kind === 'literal') {
                if (substr($text, $position, strlen($part)) !== $part) {
                    throw new \UnexpectedValueException(sprintf('Expected "%s" at character %d', $part, $position + 1));
                }
                $position += strlen($part);
            } else {
                [$field, $value, $position] = $this->readToken($part, $text, $position);
                $fields[$field] = $value;
            }
        }
        if ($position !== strlen($text)) {
            throw new \UnexpectedValueException(sprintf('Unexpected text at character %d', $position + 1));
        }
        if (!Calendar::isValidDate($fields['year'], $fields['month'], $fields['day'])) {
            throw new \UnexpectedValueException('The date does not exist');
        }
        $weekday = Calendar::weekday(Calendar::daysFromCivil($fields['year'], $fields['month'], $fields['day']));
        if (isset($fields['weekday']) && $fields['weekday'] !== $weekday) {
            throw new \UnexpectedValueException('The weekday is not the date\'s');
        }
        unset($fields['weekday']);

        return $fields;
    }

    /**
     * @param string $token
     * @param string $text
     * @param int    $position
     * @return array [field, value, next position]
     * @throws \UnexpectedValueException
     */
    private function readToken(string $token, string $text, int $position): array
    {
        $field = self::TOKENS[$token];
        if ($token === 'MMM' || $token === 'EEE') {
            $names = $token === 'MMM' ? self::MONTHS : self::WEEKDAYS;
            $index = array_search(substr($text, $position, 3), $names, true);
            if ($index === false) {
                throw new \UnexpectedValueException(sprintf('Expected a %s name at character %d', $field, $position + 1));
            }

            return [$field, $index + 1, $position + 3];
        }
        if ($token === 'XXX') {
            return $this->readOffset($text, $position);
        }
        [$width, $max] = self::NUMBERS[$token];
        $digits = substr($text, $position, $width);
        if (strlen($digits) !== $width || !ctype_digit($digits) || (int) $digits > $max) {
            throw new \UnexpectedValueException(sprintf('Expected the %s (%s) at character %d', $field, $token, $position + 1));
        }

        return [$field, (int) $digits, $position + $width];
    }

    /**
     * @param string $text
     * @param int    $position
     * @return array ['offset', seconds, next position]
     * @throws \UnexpectedValueException
     */
    private function readOffset(string $text, int $position): array
    {
        if (substr($text, $position, 1) === 'Z') {
            return ['offset', 0, $position + 1];
        }
        if (preg_match('/^([+-])(\d{2}):(\d{2})/', substr($text, $position, 6), $match) !== 1
            || (int) $match[2] > 23 || (int) $match[3] > 59) {
            throw new \UnexpectedValueException(sprintf('Expected an offset (Z or ±HH:MM) at character %d', $position + 1));
        }
        $seconds = ((int) $match[2] * 60 + (int) $match[3]) * 60;

        return ['offset', $match[1] === '-' ? -$seconds : $seconds, $position + 6];
    }

    /**
     * @param string $pattern
     * @param int    $index The opening quote
     * @return array [literal text, index after the closing quote]
     * @throws \InvalidArgumentException When the quote is not closed
     */
    private static function quoted(string $pattern, int $index): array
    {
        if (substr($pattern, $index, 2) === "''") {
            return ["'", $index + 2];
        }
        $literal = '';
        $index++;
        $length = strlen($pattern);
        while ($index < $length) {
            if ($pattern[$index] === "'") {
                if (substr($pattern, $index, 2) !== "''") {
                    return [$literal, $index + 1];
                }
                $literal .= "'";
                $index += 2;
                continue;
            }
            $literal .= $pattern[$index];
            $index++;
        }
        throw new \InvalidArgumentException('A quote in the date format is not closed');
    }
}
