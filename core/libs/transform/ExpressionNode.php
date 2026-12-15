<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * One node of a validated expression tree (Transform D-002), with the JSON path
 * errors on it report. ExpressionValidator builds the tree; Evaluator walks it.
 *
 * - literal: `value` is the constant (a Decimal for `{"decimal": ...}`).
 * - field: `value` is the path's segments.
 * - call: `value` is the FunctionDefinition, `children` the arguments.
 * - list: `children` the items.
 * - object: `children` the values, by key.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ExpressionNode
{
    public const LITERAL = 'literal';
    public const FIELD = 'field';
    public const CALL = 'call';
    public const LIST = 'list';
    public const OBJECT = 'object';

    /**
     * @var string
     */
    public $kind;

    /**
     * @var mixed
     */
    public $value;

    /**
     * @var array<int|string, ExpressionNode>
     */
    public $children;

    /**
     * @var string
     */
    public $path;

    /**
     * @param string                            $kind
     * @param mixed                             $value
     * @param array<int|string, ExpressionNode> $children
     * @param string                            $path
     */
    public function __construct(string $kind, $value, array $children, string $path)
    {
        $this->kind = $kind;
        $this->value = $value;
        $this->children = $children;
        $this->path = $path;
    }

    /**
     * The JSON path below a node's path: `.key` (or `["key"]` when the key is
     * not a plain name) for an object key, `[n]` for a list index. At the root
     * a plain key has no dot, e.g. `concat[1].field`.
     *
     * @param string     $base
     * @param int|string $step
     * @return string
     */
    public static function childPath(string $base, $step): string
    {
        if (is_int($step)) {
            return $base . '[' . $step . ']';
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $step) === 1) {
            return $base === '' ? $step : $base . '.' . $step;
        }

        return $base . '[' . json_encode($step, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ']';
    }
}
