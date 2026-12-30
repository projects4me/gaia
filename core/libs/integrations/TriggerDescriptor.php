<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One inbound webhook event type a connector accepts, with the JSON schema of its payload (Integrations D-001;
 * PP-009: only declared types are taken in), and the default mappings the workflow editor pre-fills a native step
 * with when the step follows this trigger (Integrations D-028; ConnectorDefaults checks them). Pollable streams are a
 * later slice.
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
     * @var array<string, array<string, mixed>> Config by native action kind
     */
    private array $defaultMappings;

    /**
     * @param string $eventType e.g. release.published
     * @param array $payloadSchema JSON schema of the payload, decoded
     * @param array $defaultMappings Native action kind => config (field => brace text or {"expr": tree}), e.g.
     *                               `['create_issue' => ['subject' => '{event.issue.fields.summary}']]`
     * @throws \InvalidArgumentException When the event type is not a valid name or the mappings are not of that shape
     */
    public function __construct(string $eventType, array $payloadSchema, array $defaultMappings = [])
    {
        if (!preg_match(OperationDescriptor::NAME_PATTERN, $eventType)) {
            throw new \InvalidArgumentException('Invalid webhook event type ' . var_export($eventType, true) . '.');
        }
        $this->eventType = $eventType;
        $this->payloadSchema = $payloadSchema;
        $this->defaultMappings = DefaultMap::of($defaultMappings, "Trigger {$eventType} defaultMappings");
    }

    public function eventType(): string
    {
        return $this->eventType;
    }

    public function payloadSchema(): array
    {
        return $this->payloadSchema;
    }

    /**
     * @return array<string, array<string, mixed>> Config by native action kind; empty when the trigger declares none
     */
    public function defaultMappings(): array
    {
        return $this->defaultMappings;
    }
}
