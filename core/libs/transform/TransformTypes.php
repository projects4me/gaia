<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * The language's types (Transform doc §3) and how a value or a signature type
 * matches a parameter's type. A signature type is one name or several joined by
 * `|`, e.g. `string|list`. `number` is integer or decimal, `date` and
 * `datetime` are strings (their format is the function's to check) and `any`
 * takes every value. Null passes every type check: what a function does with
 * null is its null behaviour (Transform D-004).
 *
 * In PHP an empty array is both an empty list and an empty object, so it
 * matches either.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TransformTypes
{
    /**
     * The names a signature may use.
     */
    public const NAMES = [
        'any', 'string', 'integer', 'decimal', 'number', 'boolean', 'null', 'date', 'datetime', 'list', 'object',
    ];

    /**
     * The value types each signature name takes.
     */
    private const VALUE_TYPES = [
        'string' => ['string'],
        'integer' => ['integer'],
        'decimal' => ['decimal'],
        'number' => ['integer', 'decimal'],
        'boolean' => ['boolean'],
        'null' => ['null'],
        'date' => ['string'],
        'datetime' => ['string'],
        'list' => ['list'],
        'object' => ['object'],
    ];

    /**
     * The largest integer both PHP and JavaScript hold exactly (2^53).
     */
    public const MAX_INTEGER = 9007199254740992;

    /**
     * @param string $type
     * @return bool Whether the type is one name or a `|` union of names
     */
    public static function isValid(string $type): bool
    {
        foreach (explode('|', $type) as $name) {
            if (!in_array($name, self::NAMES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The value type of an evaluated value: null, boolean, integer, decimal,
     * string, list or object.
     *
     * @param mixed $value
     * @return string
     */
    public static function of($value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'boolean';
        }
        if (is_int($value)) {
            return 'integer';
        }
        if ($value instanceof Decimal) {
            return 'decimal';
        }
        if (is_string($value)) {
            return 'string';
        }
        if (is_array($value)) {
            return array_is_list($value) ? 'list' : 'object';
        }

        return 'unknown';
    }

    /**
     * Whether an evaluated value may be passed where a type is asked for.
     *
     * @param mixed  $value
     * @param string $type
     * @return bool
     */
    public static function matches($value, string $type): bool
    {
        if ($value === null) {
            return true;
        }
        $accepted = self::valueTypes($type);
        if ($accepted === null) {
            return true;
        }
        if ($value === []) {
            return in_array('list', $accepted, true) || in_array('object', $accepted, true);
        }

        return in_array(self::of($value), $accepted, true);
    }

    /**
     * Whether a node whose type is known before evaluation (a literal's, or a
     * function's return type) could match a parameter's type: some value type
     * is in both.
     *
     * @param string $known
     * @param string $type
     * @return bool
     */
    public static function overlaps(string $known, string $type): bool
    {
        $left = self::valueTypes($known);
        $right = self::valueTypes($type);
        if ($left === null || $right === null || in_array('null', $left, true)) {
            return true;
        }

        return array_intersect($left, $right) !== [];
    }

    /**
     * @param string $type
     * @return string[]|null The value types the type takes; null for any
     */
    private static function valueTypes(string $type): ?array
    {
        $accepted = [];
        foreach (explode('|', $type) as $name) {
            if ($name === 'any') {
                return null;
            }
            $accepted = array_merge($accepted, self::VALUE_TYPES[$name] ?? []);
        }

        return array_values(array_unique($accepted));
    }
}
