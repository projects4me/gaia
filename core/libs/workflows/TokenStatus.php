<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The states of a run token, one position of a workflow run (Workflows D-004). A token is active while its branch
 * moves, waiting while its node waits for an actor, arrived when it reached a join and waits for the other branches,
 * done when its branch ended, failed when the run failed (Workflows D-006) and cancelled when the run was cancelled.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TokenStatus
{
    public const ACTIVE = 'active';
    public const WAITING = 'waiting';
    public const ARRIVED = 'arrived';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
}
