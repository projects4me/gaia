<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The event a connector parsed from a webhook delivery (Integrations D-001): the sender's delivery id (the inbox
 * dedupes on it), the event type and the payload, and optionally the remote record the event is about (remoteType,
 * remoteId), which the inbound_webhook trigger resolves to its linked Gaia record (Integrations D-015).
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
    private ?string $remoteType;
    private ?string $remoteId;

    /**
     * The longest remote id the inbox and the links hold.
     */
    public const MAX_REMOTE_ID = 255;

    /**
     * @param string $deliveryId
     * @param string $eventType
     * @param array $payload
     * @param string|null $remoteType The type of the remote record the event is about, e.g. jira.issue
     * @param string|null $remoteId   Its id on the remote; given with $remoteType or not at all
     * @throws \InvalidArgumentException When the delivery id or event type is empty, or the remote reference is
     *                                   half given, its type is not a remote type or its id is blank, padded or too long
     */
    public function __construct(
        string $deliveryId,
        string $eventType,
        array $payload,
        ?string $remoteType = null,
        ?string $remoteId = null
    ) {
        if (trim($deliveryId) === '' || trim($eventType) === '') {
            throw new \InvalidArgumentException('A webhook event needs a delivery id and an event type.');
        }
        if (($remoteType === null) !== ($remoteId === null)) {
            throw new \InvalidArgumentException('A webhook event names a remote record by both its type and its id.');
        }
        if ($remoteType !== null && (!preg_match(OperationLink::REMOTE_TYPE_PATTERN, $remoteType) || strlen($remoteType) > 100)) {
            throw new \InvalidArgumentException('Invalid remote type ' . var_export($remoteType, true) . '.');
        }
        if ($remoteId !== null && (trim($remoteId) === '' || trim($remoteId) !== $remoteId || strlen($remoteId) > self::MAX_REMOTE_ID)) {
            throw new \InvalidArgumentException('A webhook event\'s remote id is set, has no surrounding whitespace and is at most ' . self::MAX_REMOTE_ID . ' characters.');
        }
        $this->deliveryId = $deliveryId;
        $this->eventType = $eventType;
        $this->payload = $payload;
        $this->remoteType = $remoteType;
        $this->remoteId = $remoteId;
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

    /**
     * @return string|null The remote record's type, null when the event names none
     */
    public function remoteType(): ?string
    {
        return $this->remoteType;
    }

    /**
     * @return string|null The remote record's id, null when the event names none
     */
    public function remoteId(): ?string
    {
        return $this->remoteId;
    }
}
