<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

/**
 * An agent's allowed commands (`agents.allowedCommands`): the tools and
 * commands the runtime lets the agent run without a prompt (Runtime D-019).
 * Stored as a JSON list of permission rules in Claude Code form: `Tool` or
 * `Tool(pattern)`. A bare `Bash` or `Bash(*)` is refused, because it would
 * switch the prompt off for every command.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Foundation
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentAllowedCommands
{
    public const MAX_ENTRIES = 100;

    public const MAX_LENGTH = 200;

    /**
     * Tools whose rule must always carry a pattern.
     *
     * @var string[]
     */
    private const PATTERN_REQUIRED = ['Bash'];

    /**
     * The first problem of a stored list as a message naming the entry, or
     * null when the list is valid (null and '' are an empty list).
     *
     * @param  mixed $stored JSON text of a list.
     * @return string|null
     */
    public static function problem($stored)
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        $rules = json_decode((string) $stored, true);
        if (!is_array($rules) || ($rules !== [] && array_keys($rules) !== range(0, count($rules) - 1))) {
            return 'allowedCommands must be a JSON list of permission rules, such as ["Bash(dev-tools/ai/ai design-review:*)"]';
        }

        if (count($rules) > self::MAX_ENTRIES) {
            return 'allowedCommands holds at most ' . self::MAX_ENTRIES . ' entries';
        }

        foreach ($rules as $rule) {
            $reason = self::ruleProblem($rule);
            if ($reason !== null) {
                $shown = is_string($rule) ? $rule : json_encode($rule);
                return 'allowedCommands entry "' . mb_substr((string) $shown, 0, 60) . '" ' . $reason;
            }
        }

        return null;
    }

    /**
     * @param  mixed $rule
     * @return string|null Why the rule is refused, null when valid.
     */
    private static function ruleProblem($rule)
    {
        if (!is_string($rule)) {
            return 'is not a string';
        }

        if ($rule === '' || mb_strlen($rule) > self::MAX_LENGTH) {
            return 'must be 1 to ' . self::MAX_LENGTH . ' characters';
        }

        if (!preg_match('/^([A-Za-z][A-Za-z0-9_.\-]*)(?:\((.+)\))?\z/s', $rule, $parts)) {
            return 'must be Tool or Tool(pattern)';
        }

        if (in_array($parts[1], self::PATTERN_REQUIRED, true)
            && (!isset($parts[2]) || preg_match('/^[\s*:]+$/', $parts[2]))
        ) {
            return 'would allow every ' . $parts[1] . ' command without a prompt';
        }

        return null;
    }
}
