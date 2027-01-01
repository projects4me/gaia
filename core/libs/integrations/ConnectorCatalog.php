<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Describes the registered connectors for the admin UI and the workflow editor: one entry per connector key and
 * version, with its configuration fields, auth types, scopes, operations (with their default inputs) and webhook
 * triggers (with their default mappings, Integrations D-028), and whether it lists custom fields (D-029). Schemas are
 * sent as declared, so an input field's x-options marker (D-025) and a payload field's x-options marker naming the
 * operation input that lists its choices (D-030) reach the editor. It reads the
 * ConnectorRegistry only; no connection data and no secret ever reaches it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorCatalog
{
    /**
     * @var ConnectorRegistry
     */
    private ConnectorRegistry $registry;

    /**
     * @param ConnectorRegistry $registry
     */
    public function __construct(ConnectorRegistry $registry)
    {
        $this->registry = $registry;
    }

    /**
     * Every registered connector version, by key and then by version.
     *
     * @return array[] Each: key, version, name, latest, authTypes, configFields, requiredScopes, operations, triggers and
     *                 customFields (whether the connector lists its triggers' custom fields, Integrations D-029).
     */
    public function all(): array
    {
        $entries = [];
        foreach ($this->registry->keys() as $key) {
            $versions = $this->registry->versions($key);
            $latest = end($versions);
            foreach ($versions as $version) {
                $entries[] = $this->entry($key, $version, $version === $latest);
            }
        }

        return $entries;
    }

    /**
     * @param string $key
     * @param string $version
     * @param bool   $latest
     * @return array
     */
    private function entry(string $key, string $version, bool $latest): array
    {
        $connector = $this->registry->get($key, $version);
        $description = $connector->describe();

        return [
            'key' => $description->key(),
            'version' => $description->version(),
            'name' => $description->name(),
            'latest' => $latest,
            'authTypes' => $description->authTypes(),
            'configFields' => $this->fields($description),
            'requiredScopes' => $description->requiredScopes(),
            'operations' => $this->operations($connector),
            'triggers' => $this->triggers($connector),
            'customFields' => $connector instanceof ProvidesCustomFields,
        ];
    }

    /**
     * @param mixed $description The connector's description.
     * @return array[]
     */
    private function fields($description): array
    {
        $fields = [];
        foreach ($description->configFields() as $field) {
            $fields[] = [
                'name' => $field->name(),
                'label' => $field->label(),
                'type' => $field->type(),
                'required' => $field->isRequired(),
                'secret' => $field->isSecret(),
            ];
        }

        return $fields;
    }

    /**
     * @param mixed $connector
     * @return array[]
     */
    private function operations($connector): array
    {
        $operations = [];
        foreach ($connector->operations() as $operation) {
            $operations[] = [
                'name' => $operation->name(),
                'sideEffectClass' => $operation->sideEffect(),
                'inputSchema' => $operation->inputSchema(),
                'outputSchema' => $operation->outputSchema(),
                'businessOutcomes' => $operation->businessOutcomes(),
                'idempotent' => $operation->isIdempotent(),
                'defaultInputs' => self::object($operation->defaultInputs()),
            ];
        }

        return $operations;
    }

    /**
     * @param mixed $connector
     * @return array[]
     */
    private function triggers($connector): array
    {
        $triggers = [];
        foreach ($connector->triggers() as $trigger) {
            $triggers[] = [
                'eventType' => $trigger->eventType(),
                'payloadSchema' => $trigger->payloadSchema(),
                'defaultMappings' => self::object($trigger->defaultMappings()),
            ];
        }

        return $triggers;
    }

    /**
     * Default mappings as a JSON object: an empty map is `{}`, not `[]`.
     *
     * @param array $map
     * @return array|\stdClass
     */
    private static function object(array $map)
    {
        return $map === [] ? new \stdClass() : $map;
    }
}
