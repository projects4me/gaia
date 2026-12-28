<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ParsesWebhookBatches;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The fake connector posting several events in one delivery (Integrations D-019), as Asana does: the body is
 * `{"events": [{"type": ..., "id": ...}, ...]}` with no delivery id, so each event's delivery id is the hash of its
 * JSON and an event with an id names that fake record (D-015). `{"events": []}` is a heartbeat.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BatchingFakeConnector extends FakeConnector implements ParsesWebhookBatches
{
    /**
     * {@inheritdoc}
     */
    public function parseWebhookBatch(WebhookRequest $request, ConnectorConnection $connection): array
    {
        $payload = json_decode($request->body(), true);
        if (!is_array($payload) || !is_array($payload['events'] ?? null)) {
            throw ConnectorError::nonRetryable('Fake system batch has no events list.');
        }
        $events = [];
        foreach ($payload['events'] as $event) {
            if (!is_array($event) || !is_string($event['type'] ?? null) || $event['type'] === '') {
                throw ConnectorError::nonRetryable('Fake system batch holds an event with no type.');
            }
            $remoteId = is_string($event['id'] ?? null) && $event['id'] !== '' ? $event['id'] : null;
            $events[] = new WebhookEvent(
                hash('sha256', (string) json_encode($event)),
                $event['type'],
                $event,
                $remoteId === null ? null : self::RECORD,
                $remoteId
            );
        }

        return $events;
    }
}
