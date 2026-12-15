<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The config value types of a sub-process and of a called trigger (Workflows D-011): `workflow` (the called
 * workflow's id; NodeConfigRules checks it exists), `nameList` (the inputs a called trigger declares: unique names)
 * and `inputMap` / `outputMap` (name => a value or an expression: what a sub-process passes, what a called workflow
 * hands back). A name starts with a letter or `_` and holds letters, digits and `_` only.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SubProcessConfig
{
    public const WORKFLOW = 'workflow';
    public const NAME_LIST = 'nameList';
    public const INPUT_MAP = 'inputMap';
    public const OUTPUT_MAP = 'outputMap';

    /**
     * The types this class checks.
     */
    public const TYPES = [self::WORKFLOW, self::NAME_LIST, self::INPUT_MAP, self::OUTPUT_MAP];

    /**
     * The problem with a value of one of TYPES, or null when it is valid.
     *
     * @param  string $name  The config field.
     * @param  string $type
     * @param  mixed  $value
     * @return string|null
     */
    public static function error($name, $type, $value)
    {
        if ($type === self::WORKFLOW) {
            return is_string($value) && trim($value) !== '' && !NodeKindCatalog::isExpression($value)
                ? null : "config.{$name} must be the id of a workflow.";
        }
        if ($type === self::NAME_LIST) {
            return self::nameListError($name, $value);
        }

        return self::mapError($name, $value);
    }

    /**
     * The names of a `nameList` value, or of the keys of a map value; none when it is not one.
     *
     * @param  mixed $value
     * @return string[]
     */
    public static function names($value)
    {
        if (!is_array($value)) {
            return [];
        }
        $names = self::isList($value) ? $value : array_keys($value);

        return array_values(array_map('strval', array_filter($names, 'is_string')));
    }

    /**
     * The trigger of a version's nodes when it is a called trigger.
     *
     * @param  array $nodes
     * @return array|null The node.
     */
    public static function calledTrigger(array $nodes)
    {
        foreach ($nodes as $node) {
            if ($node['category'] === NodeKindCatalog::TRIGGER) {
                return $node['kind'] === NodeKindCatalog::CALLED ? $node : null;
            }
        }

        return null;
    }

    /**
     * Whether a sub-process step passes exactly the inputs its called trigger declares, in any order.
     *
     * @param  string[] $declared
     * @param  string[] $given
     * @return bool
     */
    public static function inputsMatch(array $declared, array $given)
    {
        sort($declared);
        sort($given);

        return $declared === $given;
    }

    /**
     * Whether a value is a name.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isName($value)
    {
        return is_string($value) && (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value);
    }

    /**
     * @param  string $name
     * @param  mixed  $value
     * @return string|null
     */
    private static function nameListError($name, $value)
    {
        if (!is_array($value) || !self::isList($value)) {
            return "config.{$name} must be a list of names.";
        }
        foreach ($value as $i => $item) {
            if (!self::isName($item)) {
                return "config.{$name}[{$i}] must be a name of letters, digits and _.";
            }
        }
        if (count(array_unique($value)) !== count($value)) {
            return "config.{$name} must not name an input twice.";
        }

        return null;
    }

    /**
     * @param  string $name
     * @param  mixed  $value
     * @return string|null
     */
    private static function mapError($name, $value)
    {
        // An empty JSON object decodes as an empty array.
        if (!is_array($value) || ($value !== [] && self::isList($value))) {
            return "config.{$name} must be an object of name => value.";
        }
        foreach ($value as $key => $setting) {
            if (!self::isName((string) $key)) {
                return "config.{$name}.{$key} must be a name of letters, digits and _.";
            }
            if (!is_scalar($setting) && $setting !== null && !NodeKindCatalog::isTree($setting)) {
                return "config.{$name}.{$key} must be a value or an expression.";
            }
        }

        return null;
    }

    /**
     * @param  array $value
     * @return bool
     */
    private static function isList(array $value)
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }
}
