<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The states of a stored option list (Integrationoptionlist.status): pending from the request, then done or failed
 * once the `integration.options` job has run.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class OptionListStatus
{
    public const PENDING = 'pending';
    public const DONE = 'done';
    public const FAILED = 'failed';
}
