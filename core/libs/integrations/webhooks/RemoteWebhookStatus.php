<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

/**
 * The states of an Integrationwebhook, a webhook registered on the remote system (Integrations D-016): `pending`
 * until the remote confirms it, `active` once it does, `failed` when registering failed or the connection's hook
 * secret was reset, `removing` while the remote is asked to remove it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RemoteWebhookStatus
{
    public const PENDING = 'pending';
    public const ACTIVE = 'active';
    public const FAILED = 'failed';
    public const REMOVING = 'removing';

    public const ALL = [self::PENDING, self::ACTIVE, self::FAILED, self::REMOVING];

    /**
     * @param mixed $status
     * @return bool
     */
    public static function isKnown($status): bool
    {
        return is_string($status) && in_array($status, self::ALL, true);
    }
}
