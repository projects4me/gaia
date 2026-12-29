<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Reads the input fields of an operation whose choices come from the remote (Integrations D-025): a property of the
 * input schema marked `"x-options": {"dependsOn": ["project"]}`. The marked property must be a string; dependsOn
 * (optional, may be empty) names the other input properties whose values the choices depend on, without a cycle among
 * the marked fields.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class InputFieldOptions
{
    /**
     * The schema keyword that marks a property.
     */
    public const MARKER = 'x-options';

    /**
     * The marker's key listing the fields the choices depend on.
     */
    public const DEPENDS_ON = 'dependsOn';

    /**
     * The marked fields of an input schema and what each depends on.
     *
     * @param string $operation The operation's name, for the error message
     * @param array $inputSchema
     * @return array<string, string[]> dependsOn by marked field, in schema order
     * @throws \InvalidArgumentException When a marker is not valid or the dependsOn links form a cycle
     */
    public static function of(string $operation, array $inputSchema): array
    {
        $properties = is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [];
        $fields = [];
        foreach ($properties as $name => $property) {
            if (!is_array($property)) {
                continue;
            }
            if (!array_key_exists(self::MARKER, $property)) {
                continue;
            }
            $fields[(string) $name] = self::dependsOn($operation, (string) $name, $property, $properties);
        }
        foreach (array_keys($fields) as $field) {
            self::refuseCycle($operation, $field, $fields, []);
        }

        return $fields;
    }

    /**
     * Follows the dependsOn links from a marked field and refuses one that leads back to a field on the path, since the
     * editor could then never fetch the choices of either.
     *
     * @param string $operation
     * @param string $field
     * @param array<string, string[]> $fields
     * @param string[] $path The fields followed so far
     * @return void
     * @throws \InvalidArgumentException When the links form a cycle
     */
    private static function refuseCycle(string $operation, string $field, array $fields, array $path): void
    {
        if (in_array($field, $path, true)) {
            throw new \InvalidArgumentException("Operation {$operation}: " . self::DEPENDS_ON . ' forms a cycle (' . implode(' -> ', array_merge($path, [$field])) . ').');
        }
        foreach ($fields[$field] ?? [] as $other) {
            self::refuseCycle($operation, $other, $fields, array_merge($path, [$field]));
        }
    }

    /**
     * @param string $operation
     * @param string $name
     * @param array $property
     * @param array $properties
     * @return string[]
     * @throws \InvalidArgumentException When the marker is not valid
     */
    private static function dependsOn(string $operation, string $name, array $property, array $properties): array
    {
        $where = "Operation {$operation} input {$name}";
        if (($property['type'] ?? null) !== 'string') {
            throw new \InvalidArgumentException("{$where}: " . self::MARKER . ' is only allowed on a string property.');
        }
        $marker = $property[self::MARKER];
        if (!is_array($marker) || array_diff(array_keys($marker), [self::DEPENDS_ON]) !== []) {
            throw new \InvalidArgumentException("{$where}: " . self::MARKER . ' must be an object with only ' . self::DEPENDS_ON . '.');
        }
        $dependsOn = $marker[self::DEPENDS_ON] ?? [];
        if (!is_array($dependsOn) || !array_is_list($dependsOn)) {
            throw new \InvalidArgumentException("{$where}: " . self::DEPENDS_ON . ' must be a list of input names.');
        }
        $names = NameList::of($dependsOn, "{$where} " . self::DEPENDS_ON);
        if (count($names) !== count($dependsOn)) {
            throw new \InvalidArgumentException("{$where}: " . self::DEPENDS_ON . ' names a field twice.');
        }
        $dependsOn = $names;
        foreach ($dependsOn as $other) {
            if ($other === $name || !array_key_exists($other, $properties)) {
                throw new \InvalidArgumentException("{$where}: " . self::DEPENDS_ON . ' names ' . var_export($other, true) . ', which is not another input property.');
            }
        }

        return $dependsOn;
    }
}
