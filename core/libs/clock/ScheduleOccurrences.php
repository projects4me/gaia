<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Workflows\CronExpression;

/**
 * The occurrences of one schedule, either a cron expression read in an IANA
 * timezone (minute resolution) or an interval in seconds aligned to epoch
 * boundaries (so 5 s fires at :00, :05, :10 ... whatever the start time).
 * Pure date logic: it stores nothing and fires nothing.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleOccurrences
{
    /**
     * @var CronExpression|null
     */
    private $cron;

    /**
     * @var \DateTimeZone|null
     */
    private $timezone;

    /**
     * @var int
     */
    private $interval = 0;

    private function __construct()
    {
    }

    /**
     * @param  string|CronExpression $expression
     * @param  string                $timezone   IANA name, UTC when empty
     * @return self
     * @throws \InvalidArgumentException When the expression or timezone is not valid
     */
    public static function cron($expression, $timezone = 'UTC')
    {
        $occurrences = new self();
        $occurrences->cron = $expression instanceof CronExpression ? $expression : new CronExpression($expression);
        try {
            $occurrences->timezone = new \DateTimeZone($timezone ?: 'UTC');
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("has an unknown timezone '{$timezone}'.");
        }

        return $occurrences;
    }

    /**
     * The occurrences of a schedule's definition: exactly one of a cron expression (read in the timezone) and an
     * interval in seconds.
     *
     * @param  string|null     $expression
     * @param  int|string|null $intervalSeconds
     * @param  string|null     $timezone IANA name, UTC when empty
     * @return self
     * @throws \InvalidArgumentException When neither or both are given, or the one given is not valid
     */
    public static function of($expression, $intervalSeconds, $timezone = 'UTC')
    {
        $hasExpression = $expression !== null && $expression !== '';
        $hasInterval = $intervalSeconds !== null && $intervalSeconds !== '';
        if ($hasExpression === $hasInterval) {
            throw new \InvalidArgumentException('needs exactly one of a cron expression and an interval.');
        }

        return $hasExpression ? self::cron($expression, $timezone) : self::interval($intervalSeconds);
    }

    /**
     * @param  int $seconds
     * @return self
     * @throws \InvalidArgumentException When the interval is not a positive number of seconds
     */
    public static function interval($seconds)
    {
        if (!is_int($seconds) && !(is_string($seconds) && ctype_digit($seconds))) {
            throw new \InvalidArgumentException('must be a whole number of seconds.');
        }
        if (!is_int($seconds) && strlen(ltrim($seconds, '0')) > 9) {
            throw new \InvalidArgumentException('must be at most 999999999 seconds.');
        }
        if ((int) $seconds < 1) {
            throw new \InvalidArgumentException('must be at least one second.');
        }
        if ((int) $seconds > 999999999) {
            throw new \InvalidArgumentException('must be at most 999999999 seconds.');
        }
        $occurrences = new self();
        $occurrences->interval = (int) $seconds;

        return $occurrences;
    }

    /**
     * The first occurrence strictly after $after, in UTC.
     *
     * @param  \DateTimeImmutable $after
     * @return \DateTimeImmutable|null Null only for a cron expression that never matches
     */
    public function nextAfter(\DateTimeImmutable $after)
    {
        if ($this->cron !== null) {
            return $this->cron->nextAfter($after, $this->timezone);
        }

        $next = (intdiv($after->getTimestamp(), $this->interval) + 1) * $this->interval;
        if ($after->getTimestamp() < 0 && $after->getTimestamp() % $this->interval !== 0) {
            // intdiv truncates toward zero; floor for times before 1970
            $next -= $this->interval;
        }

        return (new \DateTimeImmutable('@' . $next))->setTimezone(new \DateTimeZone('UTC'));
    }
}
