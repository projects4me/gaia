<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The states of a stored connection test (Integrationconnectiontest.status): queued by the request, then passed or
 * failed once the `integration.test` job has run.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectionTestStatus
{
    public const QUEUED = 'queued';
    public const PASSED = 'passed';
    public const FAILED = 'failed';
}
