<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One inbound webhook event type a connector accepts, with the JSON schema of its payload (Integrations D-001;
 * PP-009: only declared types are taken in). Pollable streams are a later slice.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TriggerDescriptor
{
    private string $eventType;
    private array $payloadSchema;

    /**
     * @param string $eventType e.g. release.published
     * @param array $payloadSchema JSON schema of the payload, decoded
     * @throws \InvalidArgumentException When the event type is not a valid name
     */
    public function __construct(string $eventType, array $payloadSchema)
    {
        if (!preg_match(OperationDescriptor::NAME_PATTERN, $eventType)) {
            throw new \InvalidArgumentException('Invalid webhook event type ' . var_export($eventType, true) . '.');
        }
        $this->eventType = $eventType;
        $this->payloadSchema = $payloadSchema;
    }

    public function eventType(): string
    {
        return $this->eventType;
    }

    public function payloadSchema(): array
    {
        return $this->payloadSchema;
    }
}
