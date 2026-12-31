<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Evaluates Filter and Switch conditions against a run's values, and all
 * conditions of a list must hold. A condition is either:
 * - `{field, operator, value}`: `field` is a dotted path into the values,
 *   `value` may hold a brace expression (see NodeConfigRules::OPERATORS);
 * - `{expr}`: a transform expression tree that must give a boolean
 *   (Workflows D-017), evaluated through TransformContext.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConditionEvaluator
{
    /**
     * Longest text a trace keeps.
     */
    const TRACE_TEXT_LIMIT = 1000;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @param ExpressionResolver $expressions
     */
    public function __construct(ExpressionResolver $expressions)
    {
        $this->expressions = $expressions;
    }

    /**
     * The port a Filter takes: `pass` when every condition holds, else `fail`.
     *
     * @param  array                 $config
     * @param  array                 $values
     * @param  TransformContext|null $transform How `expr` conditions are evaluated; the values with the current
     *                                          catalog when null
     * @return string
     * @throws WorkflowStepException When an `expr` condition fails or does not give a boolean.
     */
    public function filter(array $config, array $values, ?TransformContext $transform = null)
    {
        return $this->traceFilter($config, $values, $transform)[0];
    }

    /**
     * The port a Switch takes: the key of the first case whose conditions
     * all hold, else the default port.
     *
     * @param  array                 $config
     * @param  array                 $values
     * @param  TransformContext|null $transform How `expr` conditions are evaluated; the values with the current
     *                                          catalog when null
     * @return string
     * @throws WorkflowStepException When an `expr` condition fails or does not give a boolean.
     */
    public function switchPort(array $config, array $values, ?TransformContext $transform = null)
    {
        return $this->traceSwitch($config, $values, $transform)[0];
    }

    /**
     * A Filter's port and what it compared: `{conditions, passed, port}`.
     *
     * @param  array                 $config
     * @param  array                 $values
     * @param  TransformContext|null $transform
     * @return array [port, outputs]
     * @throws WorkflowStepException When an `expr` condition fails or does not give a boolean.
     */
    public function traceFilter(array $config, array $values, ?TransformContext $transform = null)
    {
        $conditions = isset($config['conditions']) && is_array($config['conditions']) ? $config['conditions'] : [];
        $transform = $transform ?: new TransformContext($values);
        $trace = [];
        $passed = $this->run($conditions, $values, $transform, 'conditions', $trace);
        $port = $passed ? 'pass' : 'fail';

        return [$port, ['conditions' => $trace, 'passed' => $passed, 'port' => $port]];
    }

    /**
     * A Switch's port and what it compared: `{cases: [{port, label, matched, conditions}], port}`. Cases after the
     * first match are not evaluated, so they are not listed.
     *
     * @param  array                 $config
     * @param  array                 $values
     * @param  TransformContext|null $transform
     * @return array [port, outputs]
     * @throws WorkflowStepException When an `expr` condition fails or does not give a boolean.
     */
    public function traceSwitch(array $config, array $values, ?TransformContext $transform = null)
    {
        $cases = isset($config['cases']) && is_array($config['cases']) ? $config['cases'] : [];
        $transform = $transform ?: new TransformContext($values);
        $traced = [];
        $port = NodeKindCatalog::DEFAULT_PORT;
        foreach ($cases as $i => $case) {
            $conditions = isset($case['conditions']) && is_array($case['conditions']) ? $case['conditions'] : [];
            $trace = [];
            $matched = $conditions !== [] && $this->run($conditions, $values, $transform, "cases[{$i}].conditions", $trace);
            $traced[] = [
                'port' => isset($case['key']) ? (string) $case['key'] : null,
                'label' => isset($case['label']) ? $case['label'] : null,
                'matched' => $matched,
                'conditions' => $trace,
            ];
            if ($matched) {
                $port = (string) $case['key'];
                break;
            }
        }

        return [$port, ['cases' => $traced, 'port' => $port]];
    }

    /**
     * Whether every condition holds.
     *
     * @param  array                 $conditions
     * @param  array                 $values
     * @param  TransformContext|null $transform
     * @param  string                $path       Where the list is in the node's config, for error messages
     * @return bool
     * @throws WorkflowStepException When an `expr` condition fails or does not give a boolean.
     */
    public function all(array $conditions, array $values, ?TransformContext $transform = null, $path = 'conditions')
    {
        $trace = [];

        return $this->run($conditions, $values, $transform, $path, $trace);
    }

    /**
     * Evaluates the conditions in order, stopping at the first that does not hold, and records each one evaluated.
     *
     * @param  array                 $conditions
     * @param  array                 $values
     * @param  TransformContext|null $transform
     * @param  string                $path
     * @param  array                 $trace      Receives {field, operator, expected, actual, held} per condition
     *                                           (`{expr, held}` for an expression)
     * @return bool
     * @throws WorkflowStepException When an `expr` condition fails or does not give a boolean.
     */
    private function run(array $conditions, array $values, ?TransformContext $transform, $path, array &$trace)
    {
        foreach ($conditions as $i => $condition) {
            if (!is_array($condition)) {
                $trace[] = ['invalid' => true, 'held' => false];
                return false;
            }
            if (array_key_exists('expr', $condition)) {
                $transform = $transform ?: new TransformContext($values);
                $held = $transform->condition($condition['expr'], "{$path}[{$i}].expr");
                $trace[] = ['expr' => $condition['expr'], 'held' => $held];
            } else {
                $actual = self::plain(ExpressionResolver::path($values, isset($condition['field']) ? $condition['field'] : ''));
                $expected = $this->expressions->resolve(isset($condition['value']) ? $condition['value'] : null, $values);
                $held = $this->holds($condition, $actual, $expected);
                $trace[] = [
                    'field' => isset($condition['field']) ? $condition['field'] : '',
                    'operator' => isset($condition['operator']) ? $condition['operator'] : null,
                    'expected' => self::shorten($expected),
                    'actual' => self::shorten($actual),
                    'held' => $held,
                ];
            }
            if (!$held) {
                return false;
            }
        }

        return true;
    }

    /**
     * Text over 1,000 characters is cut with an ellipsis, in lists and objects too.
     *
     * @param  mixed $value
     * @return mixed
     */
    private static function shorten($value)
    {
        if (is_string($value)) {
            $value = mb_scrub($value, 'UTF-8');

            return mb_strlen($value) > self::TRACE_TEXT_LIMIT ? mb_substr($value, 0, self::TRACE_TEXT_LIMIT) . '…' : $value;
        }
        if (is_array($value)) {
            return array_map([self::class, 'shorten'], $value);
        }

        return $value;
    }

    /**
     * @param  array $condition
     * @param  mixed $actual    The field's value
     * @param  mixed $expected  The resolved comparison value
     * @return bool
     */
    private function holds(array $condition, $actual, $expected)
    {
        $operator = isset($condition['operator']) ? $condition['operator'] : null;

        switch ($operator) {
            case 'equals':
                return self::same($actual, $expected);
            case 'notEquals':
                return !self::same($actual, $expected);
            case 'contains':
                return is_array($actual)
                    ? self::inList($expected, $actual)
                    : $expected !== null && strpos((string) $actual, (string) $expected) !== false;
            case 'in':
                return self::inList($actual, self::listOf($expected));
            case 'notIn':
                return !self::inList($actual, self::listOf($expected));
            case 'empty':
                return self::isEmpty($actual);
            case 'notEmpty':
                return !self::isEmpty($actual);
            case 'gt':
                return !self::isEmpty($actual) && self::compare($actual, $expected) > 0;
            case 'lt':
                return !self::isEmpty($actual) && self::compare($actual, $expected) < 0;
        }

        return false;
    }

    /**
     * Values compare as text, so `5` and `"5"` are the same.
     *
     * @param  mixed $a
     * @param  mixed $b
     * @return bool
     */
    private static function same($a, $b)
    {
        $a = self::plain($a);
        $b = self::plain($b);
        if (self::isEmpty($a) || self::isEmpty($b)) {
            return self::isEmpty($a) && self::isEmpty($b);
        }

        return is_scalar($a) && is_scalar($b) && (string) $a === (string) $b;
    }

    /**
     * @param  mixed $value
     * @param  array $list
     * @return bool
     */
    private static function inList($value, array $list)
    {
        foreach ($list as $item) {
            if (self::same($value, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A list, or a comma-separated text, as a list.
     *
     * @param  mixed $value
     * @return array
     */
    private static function listOf($value)
    {
        if (is_array($value)) {
            return array_values($value);
        }
        if (self::isEmpty($value)) {
            return [];
        }

        return array_map('trim', explode(',', (string) $value));
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private static function isEmpty($value)
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * An option object (a Jira select field: `{self, value, id}`) stands for its scalar `value`; anything else,
     * including an object without a scalar `value`, is returned as it is (Workflows D-023).
     *
     * @param  mixed $value
     * @return mixed
     */
    private static function plain($value)
    {
        if (is_array($value) && array_key_exists('value', $value) && is_scalar($value['value'])
            && array_keys($value) !== range(0, count($value) - 1)) {
            return $value['value'];
        }

        return $value;
    }

    /**
     * Numbers compare as numbers, anything else as text.
     *
     * @param  mixed $a
     * @param  mixed $b
     * @return int
     */
    private static function compare($a, $b)
    {
        $a = self::plain($a);
        $b = self::plain($b);
        if (is_numeric($a) && is_numeric($b)) {
            return $a + 0 <=> $b + 0;
        }

        return strcmp(self::scalarText($a), self::scalarText($b));
    }

    /**
     * @param  mixed $value
     * @return string
     */
    private static function scalarText($value)
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
