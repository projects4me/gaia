<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

/**
 * How AI settings read stored and sent values: what counts as a switch being
 * on, and what counts as a delegable agent (a non-empty delegationScopes).
 * Shared by the Projectai rules and an agent's AI for all projects (Docs D-019).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AiSettingValues
{
    /**
     * Whether a stored or sent value means on.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isOn($value)
    {
        if (is_string($value)) {
            $value = strtolower(trim($value));
        }
        return !in_array($value, [false, 0, '0', 'f', 'false', 'off', 'no', 'n', null, ''], true);
    }

    /**
     * Delegable means a non-empty delegationScopes: not null, '', '[]' or an empty list.
     *
     * @param  mixed $scopes
     * @return bool
     */
    public static function isDelegable($scopes)
    {
        if (is_array($scopes)) {
            return count($scopes) > 0;
        }
        return is_string($scopes) && trim($scopes) !== '' && trim($scopes) !== '[]';
    }
}
