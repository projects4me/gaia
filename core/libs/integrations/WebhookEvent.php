<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The event a connector parsed from a webhook delivery (Integrations D-001): the sender's delivery id (the inbox
 * dedupes on it), the event type and the payload.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookEvent
{
    private string $deliveryId;
    private string $eventType;
    private array $payload;

    /**
     * @param string $deliveryId
     * @param string $eventType
     * @param array $payload
     * @throws \InvalidArgumentException When the delivery id or event type is empty
     */
    public function __construct(string $deliveryId, string $eventType, array $payload)
    {
        if (trim($deliveryId) === '' || trim($eventType) === '') {
            throw new \InvalidArgumentException('A webhook event needs a delivery id and an event type.');
        }
        $this->deliveryId = $deliveryId;
        $this->eventType = $eventType;
        $this->payload = $payload;
    }

    public function deliveryId(): string
    {
        return $this->deliveryId;
    }

    public function eventType(): string
    {
        return $this->eventType;
    }

    public function payload(): array
    {
        return $this->payload;
    }
}
