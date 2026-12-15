<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Checks a connector_action node's `inputs` against its operation's input schema at publish (Workflows D-015): every
 * property the schema requires is given, every given input is a property the schema declares (when it declares any),
 * and a value written as it is (not an expression) has the property's JSON type. An expression is resolved only when
 * the step runs, so only its name is checked here; the connector refuses a value that does not fit at run time.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class OperationInputs
{
    /**
     * The problems with the inputs, empty when they match the schema.
     *
     * @param  array $schema The operation's input JSON schema (an object schema)
     * @param  array $inputs name => value or expression
     * @return string[]
     */
    public static function errors(array $schema, array $inputs): array
    {
        $properties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        $required = isset($schema['required']) && is_array($schema['required']) ? $schema['required'] : [];
        $errors = [];
        foreach ($required as $name) {
            if (!array_key_exists((string) $name, $inputs) || $inputs[$name] === null || $inputs[$name] === '') {
                $errors[] = "needs the input {$name}.";
            }
        }
        foreach ($inputs as $name => $value) {
            if ($properties !== [] && !isset($properties[$name])) {
                $errors[] = "has no input {$name}; it takes " . implode(', ', array_keys($properties)) . '.';
                continue;
            }
            $type = isset($properties[$name]['type']) && is_string($properties[$name]['type'])
                ? $properties[$name]['type'] : null;
            if ($type !== null && $value !== null && !self::isExpression($value) && !self::hasType($value, $type)) {
                $errors[] = in_array($type, ['object', 'array'], true)
                    ? "takes an expression for the {$type} input {$name}; a config value holds only a scalar."
                    : "takes a {$type} as the input {$name}.";
            }
        }

        return $errors;
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private static function isExpression($value): bool
    {
        return is_string($value) && NodeKindCatalog::isExpression($value);
    }

    /**
     * Whether a value written in the config has a JSON type. An input map holds only scalars, so object and array
     * properties take only expressions.
     *
     * @param  mixed  $value
     * @param  string $type
     * @return bool
     */
    private static function hasType($value, string $type): bool
    {
        switch ($type) {
            case 'string':
                return is_string($value);
            case 'integer':
                return is_int($value);
            case 'number':
                return is_int($value) || is_float($value);
            case 'boolean':
                return is_bool($value);
            case 'object':
            case 'array':
            case 'null':
                return false;
            default:
                return true;
        }
    }
}
