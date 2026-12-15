<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

/**
 * A verified webhook delivery its connector cannot read (no delivery id, event type or payload, or one too long to
 * store): the endpoint answers 400, as a resend of the same body cannot succeed (Integrations D-007).
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookUnreadable extends \RuntimeException
{
}
