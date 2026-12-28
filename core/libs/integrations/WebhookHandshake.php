<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The optional part of the connector contract for remotes that check a callback URL before they deliver to it
 * (Integrations D-018): monday.com posts a challenge to echo, Asana sends `X-Hook-Secret` to echo and keep. The
 * webhook endpoint asks handshake() before verifyWebhook; a reply is sent as it is and the request goes no further,
 * null means the request is an ordinary delivery. A secret in the reply is stored, encrypted, on the pending
 * Integrationwebhook the request names (WebhookContext::webhookId); without one the handshake is refused. A HEAD
 * request (Trello's check) never reaches a connector: the endpoint answers it once the connection and hook secret
 * check out.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface WebhookHandshake
{
    /**
     * The answer to a handshake request, or null when the request is not one.
     *
     * @param WebhookRequest $request
     * @param WebhookContext $context
     * @return HandshakeReply|null
     * @throws ConnectorError When the request looks like a handshake but cannot be answered (it is refused)
     */
    public function handshake(WebhookRequest $request, WebhookContext $context): ?HandshakeReply;
}
