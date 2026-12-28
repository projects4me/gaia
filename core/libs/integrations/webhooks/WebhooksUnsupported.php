<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * Refuses a register or remove job because its connection's connector is not registered or does not implement
 * RegistersWebhooks (Integrations D-017): Gaia has no way to reach the remote's webhooks, so a removal has nothing to
 * delete there and soft-deletes the row instead.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhooksUnsupported extends NonRetryableJobError
{
}
