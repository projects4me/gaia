<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\FunctionCall;
use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\FunctionGroup;

/**
 * A function group for the framework's tests only; the real groups come in
 * their own issues.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SampleFunctions implements FunctionGroup
{
    /**
     * @return string
     */
    public function name(): string
    {
        return 'sample';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        return [
            new FunctionDefinition(
                'join',
                ['string'],
                'string',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => implode('', $call->values()),
                true,
                1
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
                'pick',
                ['boolean', 'any', 'any'],
                'any',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $call->value(0) ? $call->value(1) : $call->value(2),
                false,
                null,
                true
            ),
            new FunctionDefinition(
                'each',
                ['list', 'any'],
                'list',
                FunctionDefinition::NULL_HANDLE,
                2,
                function (FunctionCall $call) {
                    $out = [];
                    foreach ($call->value(0) ?? [] as $item) {
                        $out[] = $call->evaluateWith(1, ['item' => $item]);
                    }

                    return $out;
                },
                false,
                null,
                true
            ),
            new FunctionDefinition(
                'repeat',
                ['string', 'integer'],
                'string',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                function (FunctionCall $call) {
                    if ($call->value(1) < 0) {
                        throw $call->error('negative_count', 'The count must not be negative', 1);
                    }
                    $call->charge($call->value(1));

                    return str_repeat($call->value(0), $call->value(1));
                }
            ),
            new FunctionDefinition(
                'range',
                ['integer'],
                'list',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => $call->value(0) > 0 ? range(1, $call->value(0)) : []
            ),
            new FunctionDefinition(
                'clock',
                [],
                'datetime',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $call->now()
            ),
            new FunctionDefinition(
                'fail',
                [],
                'any',
                FunctionDefinition::NULL_HANDLE,
                1,
                function (FunctionCall $call) {
                    throw $call->error('division_by_zero', 'Division by zero');
                }
            ),
            new FunctionDefinition(
                'half',
                ['integer'],
                'any',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => $call->value(0) / 2
            ),
            new FunctionDefinition(
                'quotient',
                ['integer', 'integer'],
                'integer',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => intdiv($call->value(0), $call->value(1))
            ),
            new FunctionDefinition(
                'nest',
                ['integer'],
                'object',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => ['inner' => [range(1, $call->value(0))]]
            ),
            new FunctionDefinition(
                'keys',
                ['object'],
                'list',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => array_map('strval', array_keys($call->value(0)))
            ),
        ];
    }
}
