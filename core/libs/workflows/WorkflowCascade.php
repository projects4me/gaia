<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A workflow's own cascade settings (Workflows D-003): whether runs of other
 * workflows may trigger it (`allowWorkflowTriggers`) and how often it may
 * appear again in a chain it is already in (`selfTriggerLimit`, 0 = never).
 * A new workflow allows neither; workflows from before the settings existed
 * allow triggers from workflows (the column default), so their chains keep
 * working.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowCascade
{
    /**
     * Whether a new workflow allows triggers from workflows.
     */
    public const NEW_ALLOWS_WORKFLOW_TRIGGERS = false;

    /**
     * The self-trigger limit of a new workflow.
     */
    public const NEW_SELF_TRIGGER_LIMIT = 0;

    /**
     * The highest self-trigger limit the integer column holds.
     */
    public const MAX_SELF_TRIGGER_LIMIT = 2147483647;

    /**
     * The sent or stored forms of true and of false.
     */
    private const TRUE_TOKENS = ['1', 't', 'true'];
    private const FALSE_TOKENS = ['0', 'f', 'false'];

    /**
     * A stored or sent allowWorkflowTriggers as a boolean.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function allows($value)
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(self::token($value), self::TRUE_TOKENS, true);
    }

    /**
     * Whether a sent value is a boolean allowWorkflowTriggers can take.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isFlag($value)
    {
        return is_bool($value) || in_array(self::token($value), array_merge(self::TRUE_TOKENS, self::FALSE_TOKENS), true);
    }

    /**
     * A scalar value as a lower-case token; anything else as no token.
     *
     * @param  mixed $value
     * @return string|null
     */
    private static function token($value)
    {
        return is_scalar($value) ? strtolower(trim((string) $value)) : null;
    }

    /**
     * Whether a sent value is a self-trigger limit: a whole number from 0 up
     * to what the column holds.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isLimit($value)
    {
        return is_scalar($value) && !is_bool($value)
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_SELF_TRIGGER_LIMIT]]) !== false;
    }
}
