<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * What happens when a 'User task' is still not completed at its deadline (`deadline`, `escalation`): `reassign` hands
 * it to `escalateTo`, `notify` mentions `notifyUsers` on the record, and `timeout` takes the run on by the `timeout`
 * port. Reassign and notify happen once; the task then waits without a deadline.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class UserTaskEscalation
{
    public const REASSIGN = 'reassign';

    public const NOTIFY = 'notify';

    public const TIMEOUT = 'timeout';

    /**
     * The escalations a task may have.
     */
    public const ACTIONS = [self::REASSIGN, self::NOTIFY, self::TIMEOUT];

    /**
     * The extra setting each escalation needs.
     */
    private const NEEDS = [self::REASSIGN => 'escalateTo', self::NOTIFY => 'notifyUsers'];

    /**
     * @param  string $name
     * @param  mixed  $value The `escalation` setting.
     * @return string|null
     */
    public static function error($name, $value)
    {
        return is_string($value) && in_array($value, self::ACTIONS, true)
            ? null
            : "config.{$name} must be one of " . implode(', ', self::ACTIONS) . '.';
    }

    /**
     * What is wrong across the deadline and escalation settings, empty when they fit together.
     *
     * @param  array $config
     * @return string[]
     */
    public static function errors(array $config)
    {
        $set = function ($name) use ($config) {
            return isset($config[$name]) && $config[$name] !== '' && $config[$name] !== [];
        };
        $action = $set('escalation') ? $config['escalation'] : null;
        $errors = [];
        if (!$set('deadline')) {
            foreach (['escalation', 'escalateTo', 'notifyUsers'] as $name) {
                if ($set($name)) {
                    $errors[] = "config.{$name} needs config.deadline.";
                }
            }

            return $errors;
        }
        if ($action === null) {
            return ['config.escalation is required when config.deadline is set.'];
        }
        if (!in_array($action, self::ACTIONS, true)) {
            return [];
        }
        foreach (self::NEEDS as $on => $name) {
            if ($action === $on && !$set($name)) {
                $errors[] = "config.{$name} is required for escalation {$on}.";
            }
            if ($action !== $on && $set($name)) {
                $errors[] = "config.{$name} is only for escalation {$on}.";
            }
        }

        return $errors;
    }
}
