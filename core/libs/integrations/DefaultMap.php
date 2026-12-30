<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The shape of a descriptor's default mappings (Integrations D-028): a map from a name (a native action kind, or a
 * record type) to a non-empty map of field names to values. Whether the names and values fit the kind, the record type
 * or the operation's input schema is ConnectorDefaults' check, made when the connector is resolved.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class DefaultMap
{
    /**
     * @param array $map name => [field => value]
     * @param string $what What the map is, for the message
     * @return array<string, array<string, mixed>> The map as given
     * @throws \InvalidArgumentException When the map is not of that shape
     */
    public static function of(array $map, string $what): array
    {
        foreach ($map as $name => $fields) {
            if (!is_string($name) || !preg_match(OperationDescriptor::NAME_PATTERN, $name)) {
                throw new \InvalidArgumentException("{$what} has the invalid name " . var_export($name, true) . '.');
            }
            if (!is_array($fields) || $fields === []) {
                throw new \InvalidArgumentException("{$what}.{$name} must map field names to values.");
            }
            foreach (array_keys($fields) as $field) {
                if (!is_string($field) || trim($field) === '') {
                    throw new \InvalidArgumentException("{$what}.{$name} must map field names to values.");
                }
            }
        }

        return $map;
    }
}
