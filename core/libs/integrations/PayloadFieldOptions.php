<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Reads the payload fields of a trigger whose values are one of the remote's choices (Integrations D-030): a property
 * of the payload schema, at any depth, marked `"x-options": {"operation": "create_issue", "field": "issueType"}`. The
 * marker names an operation of the same connector and one of its input fields marked with x-options (D-025), so the
 * workflow editor can list the choices of that input for the payload field. The marked property must be a string
 * (or a string that may be null); ConnectorRegistry checks that the operation and its marked field exist.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class PayloadFieldOptions
{
    /**
     * The marker's key naming the operation.
     */
    public const OPERATION = 'operation';

    /**
     * The marker's key naming the operation's input field.
     */
    public const FIELD = 'field';

    /**
     * The marked payload fields of a trigger and the operation input each takes its choices from.
     *
     * @param string $eventType The trigger's event type, for the error message
     * @param array $payloadSchema
     * @return array<string, array{operation: string, field: string}> The input by dotted payload path, in schema order
     * @throws \InvalidArgumentException When a marker is not valid
     */
    public static function of(string $eventType, array $payloadSchema): array
    {
        $fields = [];
        self::collect($eventType, $payloadSchema, '', $fields);

        return $fields;
    }

    /**
     * @param string $eventType
     * @param array $schema
     * @param string $prefix The dotted path of the schema's properties, with a trailing dot when not empty
     * @param array<string, array{operation: string, field: string}> $fields
     * @return void
     * @throws \InvalidArgumentException When a marker is not valid
     */
    private static function collect(string $eventType, array $schema, string $prefix, array &$fields): void
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($properties as $name => $property) {
            if (!is_array($property)) {
                continue;
            }
            $path = $prefix . $name;
            if (array_key_exists(InputFieldOptions::MARKER, $property)) {
                $fields[$path] = self::marker($eventType, $path, $property);
            }
            self::collect($eventType, $property, $path . '.', $fields);
        }
    }

    /**
     * @param string $eventType
     * @param string $path
     * @param array $property
     * @return array{operation: string, field: string}
     * @throws \InvalidArgumentException When the marker is not valid
     */
    private static function marker(string $eventType, string $path, array $property): array
    {
        $where = "Trigger {$eventType} payload field {$path}";
        $type = $property['type'] ?? null;
        $types = is_array($type) ? array_values(array_diff($type, ['null'])) : [$type];
        if ($types !== ['string']) {
            throw new \InvalidArgumentException("{$where}: " . InputFieldOptions::MARKER . ' is only allowed on a string property.');
        }
        $marker = $property[InputFieldOptions::MARKER];
        $keys = is_array($marker) ? array_keys($marker) : [];
        sort($keys);
        if ($keys !== [self::FIELD, self::OPERATION] || !self::isName($marker[self::OPERATION]) || !self::isName($marker[self::FIELD])) {
            throw new \InvalidArgumentException("{$where}: " . InputFieldOptions::MARKER . ' must be an object with only ' . self::OPERATION . ' and ' . self::FIELD . ', each a non-empty name.');
        }

        return [self::OPERATION => $marker[self::OPERATION], self::FIELD => $marker[self::FIELD]];
    }

    /**
     * @param mixed $value
     * @return bool
     */
    private static function isName($value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value;
    }
}
