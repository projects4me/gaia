<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Checks a connection's configuration and credentials against the fields its connector describes (Integrations
 * D-002): configuration holds the plain fields, credentials the secret ones; neither takes a field the connector does
 * not describe, a required field is present and a value has its field's type.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionFields
{
    /**
     * @param ConnectorDescription $description
     * @param array $config Field name => value
     * @param array $credentialNames Names of the secrets set after the write (stored and submitted)
     * @return array|null [field, message] of the first problem, or null
     */
    public function problem(ConnectorDescription $description, array $config, array $credentialNames): ?array
    {
        $fields = $description->configFields();
        foreach (array_keys($config) as $name) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                return ['config', "config has no field {$name} for connector {$description->key()}."];
            }
            if ($field->isSecret()) {
                return ['config', "{$name} is a secret; send it in credentials."];
            }
        }
        foreach ($credentialNames as $name) {
            $field = $fields[$name] ?? null;
            if ($field === null || !$field->isSecret()) {
                return ['credentials', "credentials has no secret {$name} for connector {$description->key()}."];
            }
        }
        foreach ($fields as $name => $field) {
            if ($field->isSecret()) {
                if ($field->isRequired() && !in_array($name, $credentialNames, true)) {
                    return ['credentials', "credentials needs the secret {$name}."];
                }
                continue;
            }
            $present = array_key_exists($name, $config) && $config[$name] !== null && $config[$name] !== '';
            if (!$present) {
                if ($field->isRequired()) {
                    return ['config', "config needs the field {$name}."];
                }
                continue;
            }
            if (!$this->hasType($field, $config[$name])) {
                return ['config', "config field {$name} must be of type {$field->type()}."];
            }
        }

        return null;
    }

    /**
     * @param ConfigField $field
     * @param mixed $value
     * @return bool
     */
    private function hasType(ConfigField $field, $value): bool
    {
        switch ($field->type()) {
            case 'int':
                return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);
            case 'bool':
                return is_bool($value);
            case 'url':
                return is_string($value) && preg_match('#^https?://[^\s/]+#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;
            default:
                return is_string($value);
        }
    }
}
