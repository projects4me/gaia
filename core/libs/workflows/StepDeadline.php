<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * The end of an actor step's `deadline` setting: a duration from now, within the longest a timer may wait.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StepDeadline
{
    /**
     * When the step's time ends (UTC, as RunJournal::now()), or null when config.deadline is unset.
     *
     * @param  array    $config
     * @param  int|null $maxDays The longest a deadline may be (RuntimeConfig::timerMaxDays when null).
     * @return string|null
     * @throws WorkflowStepException When config.deadline is not a duration a delay may wait.
     */
    public static function end(array $config, ?int $maxDays = null)
    {
        if (!isset($config['deadline']) || $config['deadline'] === '') {
            return null;
        }
        $maxDays = $maxDays ?? RuntimeConfig::fromSettings()->timerMaxDays();
        try {
            $end = TimerDuration::end($config['deadline'], $maxDays, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        } catch (WorkflowStepException $e) {
            throw new WorkflowStepException(str_replace('config.duration', 'config.deadline', $e->getMessage()));
        }

        return $end->format('Y-m-d H:i:s');
    }
}
