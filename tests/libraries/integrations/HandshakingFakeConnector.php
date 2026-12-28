<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookHandshake;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The fake connector with webhook handshakes (Integrations D-018), in the two forms remotes use: a JSON body
 * `{"challenge": ...}` echoed back (monday.com), and an `X-Hook-Secret` header echoed and kept (Asana). A challenge
 * that is not text cannot be answered.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class HandshakingFakeConnector extends FakeConnector implements WebhookHandshake
{
    /**
     * {@inheritdoc}
     */
    public function handshake(WebhookRequest $request, WebhookContext $context): ?HandshakeReply
    {
        $secret = $request->header('X-Hook-Secret');
        if ($secret !== null) {
            return new HandshakeReply(200, ['X-Hook-Secret' => $secret], '', $secret);
        }
        $payload = json_decode($request->body(), true);
        if (!is_array($payload) || !array_key_exists('challenge', $payload)) {
            return null;
        }
        if (!is_string($payload['challenge'])) {
            throw ConnectorError::nonRetryable('Fake system challenge is not text.');
        }

        return new HandshakeReply(200, ['Content-Type' => 'application/json'], (string) json_encode(['challenge' => $payload['challenge']]));
    }
}
