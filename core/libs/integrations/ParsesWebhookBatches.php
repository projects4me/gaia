<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The optional part of the connector contract for remotes that post several events in one delivery (Integrations
 * D-019): Asana sends `{"events": [...]}` with no delivery id. WebhookIntake asks parseWebhookBatch() instead of
 * Connector::parseWebhook when a connector implements it, and stores each event on its own inbox row, so triggers and
 * redelivery checks work per event. The connector gives each event its own delivery id, stable across redeliveries
 * (a hash of the event's JSON, say), and names the remote record each event is about (D-015). An empty list (Asana's
 * heartbeat) is a delivery with nothing to store.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ParsesWebhookBatches
{
    /**
     * Extract every event from a verified delivery, in the order the remote sent them. Event types may be ones the
     * connector does not declare; the caller drops those (PP-009).
     *
     * @param WebhookRequest $request
     * @param ConnectorConnection $connection
     * @return WebhookEvent[] A list, possibly empty
     * @throws ConnectorError When the delivery cannot be read (non-retryable)
     */
    public function parseWebhookBatch(WebhookRequest $request, ConnectorConnection $connection): array;
}
