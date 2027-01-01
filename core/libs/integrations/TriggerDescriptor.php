<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One inbound webhook event type a connector accepts, with the JSON schema of its payload (Integrations D-001;
 * PP-009: only declared types are taken in), and the default mappings the workflow editor pre-fills a native step
 * with when the step follows this trigger (Integrations D-028; ConnectorDefaults checks them). A payload field whose
 * values are one of the remote's choices carries the `x-options` marker naming an operation input that lists them
 * (PayloadFieldOptions, Integrations D-030), checked here. Pollable streams are a later slice.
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
     * @var array<string, array{operation: string, field: string}> The operation input of each marked payload field
     */
    private array $optionFields;

    /**
     * @param string $eventType e.g. release.published
     * @param array $payloadSchema JSON schema of the payload, decoded
     * @param array $defaultMappings Native action kind => config (field => brace text or {"expr": tree}), e.g.
     *                               `['create_issue' => ['subject' => '{event.issue.fields.summary}']]`
     * @throws \InvalidArgumentException When the event type is not a valid name, the mappings are not of that shape or
     *                                   an x-options marker in the payload schema is not valid
     */
    public function __construct(string $eventType, array $payloadSchema, array $defaultMappings = [])
    {
        if (!preg_match(OperationDescriptor::NAME_PATTERN, $eventType)) {
            throw new \InvalidArgumentException('Invalid webhook event type ' . var_export($eventType, true) . '.');
        }
        $this->eventType = $eventType;
        $this->payloadSchema = $payloadSchema;
        $this->defaultMappings = DefaultMap::of($defaultMappings, "Trigger {$eventType} defaultMappings");
        $this->optionFields = PayloadFieldOptions::of($eventType, $payloadSchema);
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

    /**
     * @return array<string, array{operation: string, field: string}> The operation input whose choices each marked
     *                                                                 payload field takes, by dotted payload path
     */
    public function optionFields(): array
    {
        return $this->optionFields;
    }
}
