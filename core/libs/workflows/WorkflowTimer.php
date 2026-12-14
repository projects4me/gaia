<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * When a timer step's time comes (Clock D-007): a `delay` step's after its config.duration (TimerDuration) from the
 * moment it is taken, a `wait_until` step's at its config.until, an expression over the run (such as
 * `{issue.endDate}`) or a literal, resolved to a date and time. A date and time without a timezone is UTC; one with an
 * offset is converted to UTC; a date alone is its midnight UTC.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTimer
{
    /**
     * The kind that waits for a duration.
     */
    public const DELAY = 'delay';

    /**
     * The kind that waits until a date and time.
     */
    public const WAIT_UNTIL = 'wait_until';

    /**
     * A date, optionally with a time and a UTC offset: `2026-12-14`, `2026-12-14 09:30:00`, `2026-12-14T09:30:00Z`,
     * `2026-12-14T09:30:00+02:00`.
     */
    private const DATE_TIME = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?)?(?:Z|[+-]\d{2}:?\d{2})?$/';

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @var int
     */
    private $maxDays;

    /**
     * @param ExpressionResolver $expressions
     * @param int                $maxDays The longest a delay may wait (RuntimeConfig::timerMaxDays).
     */
    public function __construct(ExpressionResolver $expressions, int $maxDays)
    {
        $this->expressions = $expressions;
        $this->maxDays = $maxDays;
    }

    /**
     * When the step's time comes, in UTC.
     *
     * @param  string             $kind
     * @param  array              $config
     * @param  array              $values The run's values (RunContext::values).
     * @param  \DateTimeImmutable $now
     * @return \DateTimeImmutable
     * @throws WorkflowStepException When the duration is not one a delay may wait, or config.until does not resolve to
     *                               a date and time.
     */
    public function dueAt($kind, array $config, array $values, \DateTimeImmutable $now)
    {
        $utc = new \DateTimeZone('UTC');
        if ($kind === self::DELAY) {
            return TimerDuration::end($config['duration'] ?? null, $this->maxDays, $now->setTimezone($utc));
        }
        if ($kind === self::WAIT_UNTIL) {
            $until = $config['until'] ?? null;
            $value = $this->expressions->resolve($until, $values);
            $at = self::dateTime($value);
            if ($at === null) {
                throw new WorkflowStepException(
                    'config.until ' . json_encode($until) . ' did not resolve to a date and time (got '
                    . json_encode($value) . ').'
                );
            }

            return $at->setTimezone($utc);
        }

        throw new WorkflowStepException("timer step {$kind} cannot run.");
    }

    /**
     * @param  mixed $value
     * @return \DateTimeImmutable|null
     */
    private static function dateTime($value)
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromFormat('U', (string) $value->getTimestamp());
        }
        if (!is_string($value) || !preg_match(self::DATE_TIME, trim($value))) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return null;
        }
        // A date out of range (2026-02-30) parses with a warning and rolls over; it is not a date.
        $errors = \DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $at;
    }
}
