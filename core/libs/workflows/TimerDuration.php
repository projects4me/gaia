<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The duration of a delay step: an ISO-8601 duration such as `PT15M` or `P2D`, above zero and not over the configured
 * maximum (RuntimeConfig::timerMaxDays). Checked when the node is saved (NodeConfigRules) and again when the step is
 * taken, as the maximum may have changed since.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TimerDuration
{
    /**
     * The fixed start the length of a duration is measured from, so the same value gives the same answer on any day:
     * from the start of a leap year, a year or a month counts at its longest (`P1Y` is 366 days).
     */
    private const REFERENCE = '2000-01-01 00:00:00';

    /**
     * Why the value is not a duration a delay may wait, or null when it is.
     *
     * @param  mixed $value
     * @param  int   $maxDays
     * @return string|null
     */
    public static function error($value, int $maxDays)
    {
        $interval = self::interval($value);

        return $interval === null ? 'must be an ISO-8601 duration such as PT15M or P2D.' : self::lengthError($interval, $maxDays);
    }

    /**
     * When a delay of this duration from a time ends.
     *
     * @param  mixed              $value
     * @param  int                $maxDays
     * @param  \DateTimeImmutable $from
     * @return \DateTimeImmutable
     * @throws WorkflowStepException When the value is not a duration a delay may wait.
     */
    public static function end($value, int $maxDays, \DateTimeImmutable $from)
    {
        $interval = self::interval($value);
        $error = $interval === null ? self::error($value, $maxDays) : self::lengthError($interval, $maxDays);
        if ($error !== null) {
            throw new WorkflowStepException("config.duration {$error}");
        }

        return $from->add($interval);
    }

    /**
     * Why a duration is too short or too long, measured from REFERENCE, or null.
     *
     * @param  \DateInterval $interval
     * @param  int           $maxDays
     * @return string|null
     */
    private static function lengthError(\DateInterval $interval, int $maxDays)
    {
        $from = new \DateTimeImmutable(self::REFERENCE, new \DateTimeZone('UTC'));
        $end = $from->add($interval);
        if ($end <= $from) {
            return 'must be longer than zero.';
        }
        if ($end > $from->add(new \DateInterval("P{$maxDays}D"))) {
            return "must not be longer than {$maxDays} days.";
        }

        return null;
    }

    /**
     * @param  mixed $value
     * @return \DateInterval|null
     */
    private static function interval($value)
    {
        if (!is_string($value) || !preg_match('/^P(?=\d|T\d)[0-9YMWDTHS]+$/', trim($value))) {
            return null;
        }
        try {
            return new \DateInterval(trim($value));
        } catch (\Exception $e) {
            return null;
        }
    }
}
