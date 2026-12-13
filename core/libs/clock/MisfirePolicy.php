<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

/**
 * What to do with the slots a schedule missed while nothing was running
 * (Schedules decision PP-004). A pure function of the slot that fired, now and
 * the policy:
 *
 * - fire_once (default): run one catch-up, continue from the first slot after now.
 * - fire_all: run every missed slot, continue from the slot after the last one
 *   run. At most $max slots run in one go; the rest stay due.
 * - skip: run nothing late, continue from the first slot after now. A slot that
 *   is not late (no later slot has passed) still runs.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MisfirePolicy
{
    public const FIRE_ONCE = 'fire_once';
    public const FIRE_ALL = 'fire_all';
    public const SKIP = 'skip';

    /**
     * Every policy.
     */
    public const POLICIES = [self::FIRE_ONCE, self::FIRE_ALL, self::SKIP];

    /**
     * Default cap on the slots one fire_all run catches up.
     */
    public const DEFAULT_MAX = 100;

    /**
     * @param  ScheduleOccurrences $occurrences
     * @param  \DateTimeImmutable  $slot   The slot that fired
     * @param  \DateTimeImmutable  $now
     * @param  string              $policy One of the constants; fire_once when empty
     * @param  int                 $max    Cap for fire_all, at least 1
     * @return array {run: \DateTimeImmutable[], next: \DateTimeImmutable|null}
     * @throws \InvalidArgumentException When the policy is unknown
     */
    public static function plan(
        ScheduleOccurrences $occurrences,
        \DateTimeImmutable $slot,
        \DateTimeImmutable $now,
        $policy = self::FIRE_ONCE,
        $max = self::DEFAULT_MAX
    ) {
        $policy = $policy ?: self::FIRE_ONCE;
        if (!in_array($policy, self::POLICIES, true)) {
            throw new \InvalidArgumentException("has an unknown misfire policy '{$policy}'.");
        }

        $following = $occurrences->nextAfter($slot);
        $late = $following !== null && $following <= $now;

        if ($policy === self::FIRE_ALL) {
            return self::fireAll($occurrences, $slot, $now, max(1, (int) $max));
        }
        if (!$late) {
            return ['run' => [$slot], 'next' => $following];
        }

        return [
            'run' => $policy === self::SKIP ? [] : [$slot],
            'next' => $occurrences->nextAfter($now),
        ];
    }

    /**
     * @param  ScheduleOccurrences $occurrences
     * @param  \DateTimeImmutable  $slot
     * @param  \DateTimeImmutable  $now
     * @param  int                 $max
     * @return array
     */
    private static function fireAll(ScheduleOccurrences $occurrences, $slot, $now, $max)
    {
        $run = [$slot];
        $next = $occurrences->nextAfter($slot);
        while ($next !== null && $next <= $now && count($run) < $max) {
            $run[] = $next;
            $next = $occurrences->nextAfter($next);
        }

        return ['run' => $run, 'next' => $next];
    }
}
