<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Jobs;

/**
 * Thrown by a ConnectorListJob's `fetch` when the connection's connector does not have the capability the list needs
 * (Integrations D-026, D-029): the job fails the row with the message and does not retry.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Jobs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapabilityMissing extends \RuntimeException
{
}
