<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

use Gaia\Libraries\Transform\FunctionCall;
use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\FunctionGroup;

/**
 * The Logic group (Transform doc §4): if, and, or, not, coalesce, isNull and
 * isEmpty.
 *
 * - `if`, `and`, `or` and `coalesce` are lazy: only the arguments they need are
 *   evaluated, in order. A null condition gives null from `if`.
 * - `and` is false at the first false and `or` is true at the first true; with
 *   no such argument, a null argument makes the result null (three-valued
 *   logic), so `and(null, false)` is false and `and(null, true)` is null.
 * - `isEmpty` is true for null, '', an empty list and an empty object; 0 and
 *   false are not empty.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LogicFunctions implements FunctionGroup
{
    /**
     * @return string
     */
    public function name(): string
    {
        return 'logic';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        return [
            new FunctionDefinition(
                'if',
                ['boolean', 'any', 'any'],
                'any',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $this->choose($call),
                false,
                null,
                true
            ),
            new FunctionDefinition(
                'and',
                ['boolean', 'boolean'],
                'boolean',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $this->all($call, false),
                true,
                2,
                true
            ),
            new FunctionDefinition(
                'or',
                ['boolean', 'boolean'],
                'boolean',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $this->all($call, true),
                true,
                2,
                true
            ),
            new FunctionDefinition(
                'not',
                ['boolean'],
                'boolean',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => !$call->value(0)
            ),
            new FunctionDefinition(
                'coalesce',
                ['any'],
                'any',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $this->firstNotNull($call),
                true,
                1,
                true
            ),
            new FunctionDefinition(
                'isNull',
                ['any'],
                'boolean',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $call->value(0) === null
            ),
            new FunctionDefinition(
                'isEmpty',
                ['any'],
                'boolean',
                FunctionDefinition::NULL_HANDLE,
                1,
                function (FunctionCall $call) {
                    $value = $call->value(0);

                    return $value === null || $value === '' || $value === [];
                }
            ),
        ];
    }

    /**
     * @param FunctionCall $call
     * @return mixed The chosen branch's value; null for a null condition
     */
    private function choose(FunctionCall $call)
    {
        $condition = $call->value(0);
        if ($condition === null) {
            return null;
        }

        return $call->value($condition ? 1 : 2);
    }

    /**
     * @param FunctionCall $call
     * @param bool         $decisive The value that ends the evaluation (false for and, true for or)
     * @return bool|null
     */
    private function all(FunctionCall $call, bool $decisive): ?bool
    {
        $unknown = false;
        for ($index = 0; $index < $call->count(); $index++) {
            $value = $call->value($index);
            if ($value === null) {
                $unknown = true;
            } elseif ($value === $decisive) {
                return $decisive;
            }
        }

        return $unknown ? null : !$decisive;
    }

    /**
     * @param FunctionCall $call
     * @return mixed The first argument that is not null; null when all are
     */
    private function firstNotNull(FunctionCall $call)
    {
        for ($index = 0; $index < $call->count(); $index++) {
            $value = $call->value($index);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }
}
