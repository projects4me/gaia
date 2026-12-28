<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\IntegrationLog;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookHandshake;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * Answers a webhook handshake for a target WebhookTargets found (Integrations D-018), before WebhookIntake sees the
 * request: a connector implementing WebhookHandshake says whether the request is one and what to answer. A reply's
 * secret is stored on the pending webhook the request names (WebhookRegistrations); with none the handshake is
 * WebhookRefused, as is a connector that throws. The only write is that one row; nothing is called.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookHandshakes
{
    private WebhookRegistrations $registrations;
    private IntegrationLog $log;

    /**
     * @param WebhookRegistrations $registrations
     * @param IntegrationLog|null $log Writes the integration.webhook line
     */
    public function __construct(WebhookRegistrations $registrations, ?IntegrationLog $log = null)
    {
        $this->registrations = $registrations;
        $this->log = $log ?? new IntegrationLog();
    }

    /**
     * The reply to send when the request is a handshake, or null when it is a delivery for WebhookIntake.
     *
     * @param WebhookTarget $target
     * @param WebhookRequest $request
     * @param WebhookContext $context
     * @return HandshakeReply|null
     * @throws WebhookRefused When the connector cannot answer it, or its secret has no pending webhook to go to
     */
    public function answer(WebhookTarget $target, WebhookRequest $request, WebhookContext $context): ?HandshakeReply
    {
        $connector = $target->connector();
        if (!$connector instanceof WebhookHandshake) {
            return null;
        }
        try {
            $reply = $connector->handshake($request, $context);
        } catch (ConnectorError | \InvalidArgumentException $e) {
            throw $this->refused($target, WebhookRefused::BAD_HANDSHAKE);
        }
        if ($reply === null) {
            return null;
        }
        $secret = $reply->secret();
        if ($secret !== null && !$this->store($target, (string) $context->webhookId(), $secret)) {
            throw $this->refused($target, WebhookRefused::NO_PENDING_WEBHOOK);
        }
        $this->log->webhook($target->connectorKey(), $target->connectionId(), null, IntegrationLog::HANDSHAKE);

        return $reply;
    }

    /**
     * Store the handshake's secret; a failure (no encryption key, a failed write) is logged as a rejected handshake
     * before it reaches the caller, so a misconfigured key leaves a trace in the integration log.
     *
     * @param WebhookTarget $target
     * @param string $webhookId
     * @param string $secret
     * @return bool Whether there was a pending webhook to store it on
     * @throws \RuntimeException What the store threw
     */
    private function store(WebhookTarget $target, string $webhookId, string $secret): bool
    {
        try {
            return $this->registrations->storeHandshakeSecret($target->connectionId(), $webhookId, $secret);
        } catch (\RuntimeException $e) {
            $this->log->webhook($target->connectorKey(), $target->connectionId(), null, IntegrationLog::REJECTED);
            throw $e;
        }
    }

    /**
     * A refusal, logged.
     *
     * @param WebhookTarget $target
     * @param string $reason
     * @return WebhookRefused
     */
    private function refused(WebhookTarget $target, string $reason): WebhookRefused
    {
        $this->log->webhook($target->connectorKey(), $target->connectionId(), null, IntegrationLog::REJECTED);

        return new WebhookRefused($reason);
    }
}
