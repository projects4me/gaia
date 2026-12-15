<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The states of an Integrationconnection (Integrations D-003).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectionStatus
{
    public const ACTIVE = 'active';
    public const NEEDS_ATTENTION = 'needs_attention';
    public const PAUSED = 'paused';
    public const DISABLED = 'disabled';

    public const ALL = [self::ACTIVE, self::NEEDS_ATTENTION, self::PAUSED, self::DISABLED];

    /**
     * @param mixed $status
     * @return bool
     */
    public static function isKnown($status): bool
    {
        return is_string($status) && in_array($status, self::ALL, true);
    }
}
