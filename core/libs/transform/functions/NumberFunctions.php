<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

use Gaia\Libraries\Transform\Decimal;
use Gaia\Libraries\Transform\FunctionCall;
use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\FunctionGroup;
use Gaia\Libraries\Transform\TransformError;
use Gaia\Libraries\Transform\TransformTypes;

/**
 * The Number group (Transform doc §3, §4): toInteger, toDecimal, add,
 * subtract, multiply, divide, round, min, max and abs.
 *
 * Decimals are exact (bcmath), never binary floats:
 * - integers stay within ±2^53; a result outside is an `integer_overflow`
 *   error;
 * - integer with integer gives an integer, anything with a decimal gives a
 *   decimal;
 * - add and subtract keep the larger scale, multiply adds the scales, divide
 *   takes an explicit scale and rounds half up, and dividing by zero is a
 *   `division_by_zero` error;
 * - `round(value, scale, mode)` gives a decimal of that scale; the mode is
 *   halfUp, halfEven, down (toward zero) or up (away from zero);
 * - toInteger takes an integer, a whole decimal or a string of digits;
 *   toDecimal takes a number or a string such as "12.50";
 * - min and max give the argument itself, so its type is kept;
 * - a null argument gives null.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class NumberFunctions implements FunctionGroup
{
    /**
     * The most digits after the point a scale argument may ask for.
     */
    private const MAX_SCALE = 50;

    /**
     * @return string
     */
    public function name(): string
    {
        return 'numbers';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        $definitions = [
            $this->define('toInteger', ['string|number'], 'integer', fn (FunctionCall $call) => $this->toInteger($call)),
            $this->define('toDecimal', ['string|number'], 'decimal', fn (FunctionCall $call) => $this->toDecimal($call)),
        ];
        $operations = [
            'add' => fn (Decimal $left, Decimal $right) => $left->add($right),
            'subtract' => fn (Decimal $left, Decimal $right) => $left->subtract($right),
            'multiply' => fn (Decimal $left, Decimal $right) => $left->multiply($right),
        ];
        foreach ($operations as $name => $operation) {
            $definitions[] = $this->define(
                $name,
                ['number', 'number'],
                'number',
                fn (FunctionCall $call) => $this->arithmetic($call, $operation)
            );
        }
        $definitions[] = $this->define(
            'divide',
            ['number', 'number', 'integer'],
            'decimal',
            fn (FunctionCall $call) => $this->divide($call)
        );
        $definitions[] = $this->define(
            'round',
            ['number', 'integer', 'string'],
            'decimal',
            fn (FunctionCall $call) => $this->round($call)
        );
        $definitions[] = $this->define(
            'min',
            ['number'],
            'number',
            fn (FunctionCall $call) => $this->extreme($call, -1),
            true,
            1
        );
        $definitions[] = $this->define(
            'max',
            ['number'],
            'number',
            fn (FunctionCall $call) => $this->extreme($call, 1),
            true,
            1
        );
        $definitions[] = $this->define('abs', ['number'], 'number', fn (FunctionCall $call) => $this->abs($call));

        return $definitions;
    }

    /**
     * @param string   $name
     * @param string[] $params
     * @param string   $returns
     * @param callable $implementation
     * @param bool     $variadic
     * @param int|null $minArgs
     * @return FunctionDefinition A definition that gives null for a null argument
     */
    private function define(
        string $name,
        array $params,
        string $returns,
        callable $implementation,
        bool $variadic = false,
        ?int $minArgs = null
    ): FunctionDefinition {
        return new FunctionDefinition(
            $name,
            $params,
            $returns,
            FunctionDefinition::NULL_PROPAGATE,
            1,
            $implementation,
            $variadic,
            $minArgs
        );
    }

    /**
     * @param FunctionCall $call
     * @return int
     */
    private function toInteger(FunctionCall $call): int
    {
        $value = $call->value(0);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (preg_match('/^-?(0|[1-9][0-9]*)$/D', $value) !== 1) {
                throw $call->error(TransformError::INVALID_ARGUMENT, 'Not a whole number: "' . $value . '"', 0);
            }
            $value = Decimal::of($value);
        }
        if (!$value->isWhole()) {
            throw $call->error(TransformError::INVALID_ARGUMENT, 'A decimal with a fraction is not an integer; round it first', 0);
        }

        return $this->integer($call, $value->round(0, Decimal::DOWN));
    }

    /**
     * @param FunctionCall $call
     * @return Decimal
     */
    private function toDecimal(FunctionCall $call): Decimal
    {
        $value = $call->value(0);
        if (is_string($value)) {
            if (!Decimal::isValid($value)) {
                throw $call->error(TransformError::INVALID_ARGUMENT, 'Not a decimal: "' . $value . '"', 0);
            }

            return Decimal::of($value);
        }

        return $this->decimal($value);
    }

    /**
     * @param FunctionCall $call
     * @param callable     $operation fn(Decimal, Decimal): Decimal
     * @return int|Decimal
     */
    private function arithmetic(FunctionCall $call, callable $operation)
    {
        try {
            $result = $operation($this->decimal($call->value(0)), $this->decimal($call->value(1)));
        } catch (\OverflowException $overflow) {
            throw $call->error('number_too_large', $overflow->getMessage());
        }

        return is_int($call->value(0)) && is_int($call->value(1)) ? $this->integer($call, $result) : $result;
    }

    /**
     * @param FunctionCall $call
     * @return Decimal
     */
    private function divide(FunctionCall $call): Decimal
    {
        $scale = $this->scale($call, 2);
        $divisor = $this->decimal($call->value(1));
        if ($divisor->isZero()) {
            throw $call->error('division_by_zero', 'Division by zero', 1);
        }

        return $this->decimal($call->value(0))->divide($divisor, $scale);
    }

    /**
     * @param FunctionCall $call
     * @return Decimal
     */
    private function round(FunctionCall $call): Decimal
    {
        $scale = $this->scale($call, 1);
        $mode = $call->value(2);
        if (!in_array($mode, Decimal::MODES, true)) {
            throw $call->error(
                TransformError::INVALID_ARGUMENT,
                'The rounding mode must be one of ' . implode(', ', Decimal::MODES),
                2
            );
        }

        return $this->decimal($call->value(0))->round($scale, $mode);
    }

    /**
     * @param FunctionCall $call
     * @param int          $direction -1 for the smallest, 1 for the largest
     * @return int|Decimal
     */
    private function extreme(FunctionCall $call, int $direction)
    {
        $values = $call->values();
        $best = $values[0];
        foreach ($values as $value) {
            if ($this->decimal($value)->compare($this->decimal($best)) === $direction) {
                $best = $value;
            }
        }

        return $best;
    }

    /**
     * @param FunctionCall $call
     * @return int|Decimal
     */
    private function abs(FunctionCall $call)
    {
        $value = $call->value(0);

        return is_int($value) ? $this->integer($call, $this->decimal($value)->abs()) : $value->abs();
    }

    /**
     * @param FunctionCall $call
     * @param int          $index
     * @return int The scale argument, within 0 and MAX_SCALE
     */
    private function scale(FunctionCall $call, int $index): int
    {
        $scale = $call->value($index);
        if ($scale < 0 || $scale > self::MAX_SCALE) {
            throw $call->error(
                TransformError::INVALID_ARGUMENT,
                'The scale must be between 0 and ' . self::MAX_SCALE,
                $index
            );
        }

        return $scale;
    }

    /**
     * @param int|Decimal $value
     * @return Decimal
     */
    private function decimal($value): Decimal
    {
        return is_int($value) ? Decimal::fromInt($value) : $value;
    }

    /**
     * @param FunctionCall $call
     * @param Decimal      $value A whole number
     * @return int
     * @throws TransformError When it is beyond ±2^53
     */
    private function integer(FunctionCall $call, Decimal $value): int
    {
        $max = Decimal::fromInt(TransformTypes::MAX_INTEGER);
        if ($value->abs()->compare($max) > 0) {
            throw $call->error('integer_overflow', 'An integer must be within ±' . TransformTypes::MAX_INTEGER);
        }

        return (int) $value->digits();
    }
}
