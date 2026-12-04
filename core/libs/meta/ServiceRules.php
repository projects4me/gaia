<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Meta;

/**
 * The rules of a model's `acl.service` metadata, one per service kind (D-078). `acl.service` is either one rule or a
 * list of rules; each rule holds its own `kinds`, `actions`, `filter`, `fields`, `systemFields`, `scopes` and
 * `ignoreGroups` (see `Gaia\Libraries\Security\ServiceAccess`):
 *
 *     'acl' => [
 *         'service' => [
 *             ['actions' => ['get'], 'kinds' => ['runtime'], 'filter' => 'Workspace.runtimeId IN (...)'],
 *             ['actions' => ['get'], 'kinds' => ['mnemosyne'], 'filter' => 'Workspace.deleted = false'],
 *         ],
 *     ],
 *
 * The single-rule form (an array with keys such as `kinds`) means a list of that one rule. A kind may be named in
 * one rule of a model only; apply() checks this when the metadata is loaded, so a model that names a kind twice
 * fails fast instead of answering by whichever rule comes first.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceRules
{
    /**
     * This function returns the rules of an `acl.service` value as a list of arrays; empty when it declares none.
     *
     * @param mixed $service The `acl.service` value: one rule, a list of rules, or nothing
     * @return array[]
     */
    public static function of($service)
    {
        $service = self::toArray($service);
        if ($service === []) {
            return [];
        }

        if (!self::isList($service)) {
            return [$service];
        }

        $rules = [];
        foreach ($service as $rule) {
            $rule = self::toArray($rule);
            if ($rule !== []) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * This function returns the rule of an `acl.service` value that names the kind; empty when none does.
     *
     * @param mixed $service
     * @param string $kind e.g. runtime
     * @return array
     */
    public static function forKind($service, $kind)
    {
        foreach (self::of($service) as $rule) {
            if (in_array((string) $kind, self::kinds($rule), true)) {
                return $rule;
            }
        }

        return [];
    }

    /**
     * This function returns the kinds a rule names.
     *
     * @param array $rule
     * @return string[]
     */
    public static function kinds(array $rule)
    {
        $kinds = isset($rule['kinds']) && is_array($rule['kinds']) ? $rule['kinds'] : [];

        return array_values(array_filter($kinds, 'is_string'));
    }

    /**
     * This function validates a model's service rules and returns the metadata unchanged.
     *
     * @param string $model Model name, for the error message
     * @param array $metadata The model's metadata, as in app/metadata/model/{Model}.php
     * @return array
     * @throws \Gaia\Exception\Exception When the rules are malformed or a kind is named in two rules
     */
    public static function apply($model, array $metadata)
    {
        $service = $metadata['acl']['service'] ?? null;
        if ($service === null) {
            return $metadata;
        }

        $problem = self::problem($service);
        if ($problem !== null) {
            throw new \Gaia\Exception\Exception("Model {$model} has an invalid acl.service: {$problem}.");
        }

        $seen = [];
        foreach (self::of($service) as $rule) {
            foreach (array_unique(self::kinds($rule)) as $kind) {
                if (isset($seen[$kind])) {
                    throw new \Gaia\Exception\Exception(
                        "Model {$model} names service kind '{$kind}' in more than one acl.service rule; a kind takes one rule."
                    );
                }
                $seen[$kind] = true;
            }
        }

        return $metadata;
    }

    /**
     * This function names what is malformed in a declared `acl.service` value, so a typo fails at load instead of
     * silently denying the kind; null when it is well formed.
     *
     * @param mixed $service
     * @return string|null
     */
    private static function problem($service)
    {
        $value = self::toArray($service);
        if ($value === []) {
            return 'it must be a rule or a non-empty list of rules';
        }

        $items = self::isList($value) ? $value : [$value];
        foreach ($items as $rule) {
            $rule = self::toArray($rule);
            if ($rule === [] || self::isList($rule)) {
                return 'each item of the list must be a rule';
            }
            $kinds = $rule['kinds'] ?? null;
            if (!is_array($kinds) || $kinds === [] || count(self::kinds($rule)) !== count($kinds)) {
                return 'each rule must name its kinds as a non-empty list of strings';
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     * @return array
     */
    private static function toArray($value)
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            $value = $value->toArray();
        }

        return is_array($value) ? $value : [];
    }

    /**
     * @param array $value A non-empty array
     * @return bool
     */
    private static function isList(array $value)
    {
        return array_keys($value) === range(0, count($value) - 1);
    }
}
