<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * What a function's implementation sees of one call (Transform D-004): its
 * arguments, evaluated once on first use and checked against the signature's
 * types, a way to evaluate an argument again with bindings (map, filter), the
 * evaluation time from the context and a way to fail with the call's path.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class FunctionCall
{
    /**
     * @var Evaluation
     */
    private $evaluation;

    /**
     * @var FunctionDefinition
     */
    private $definition;

    /**
     * @var ExpressionNode
     */
    private $node;

    /**
     * @var array<int, mixed>
     */
    private $values = [];

    /**
     * @param Evaluation         $evaluation
     * @param FunctionDefinition $definition
     * @param ExpressionNode     $node The call node
     */
    public function __construct(Evaluation $evaluation, FunctionDefinition $definition, ExpressionNode $node)
    {
        $this->evaluation = $evaluation;
        $this->definition = $definition;
        $this->node = $node;
    }

    /**
     * @return int How many arguments the call has
     */
    public function count(): int
    {
        return count($this->node->children);
    }

    /**
     * The value of an argument, evaluated on first use.
     *
     * @param int $index
     * @return mixed
     * @throws TransformError When it is not of the parameter's type
     */
    public function value(int $index)
    {
        if (!array_key_exists($index, $this->values)) {
            $this->values[$index] = $this->checked($index, $this->evaluation->evaluate($this->argument($index)));
        }

        return $this->values[$index];
    }

    /**
     * @return array<int, mixed> Every argument's value
     * @throws TransformError
     */
    public function values(): array
    {
        $values = [];
        for ($index = 0; $index < $this->count(); $index++) {
            $values[] = $this->value($index);
        }

        return $values;
    }

    /**
     * Evaluate an argument again with names added to the context, e.g. map's
     * expression once per item. Every evaluation counts its steps.
     *
     * @param int   $index
     * @param array $bindings
     * @return mixed
     * @throws TransformError
     */
    public function evaluateWith(int $index, array $bindings)
    {
        return $this->evaluation->evaluateWith($this->argument($index), $bindings);
    }

    /**
     * @return mixed The evaluation time from the context's `now`; expressions never read the clock
     */
    public function now()
    {
        return $this->evaluation->context()['now'] ?? null;
    }

    /**
     * Count extra steps for work beyond evaluating nodes (a sort, a split).
     *
     * @param int $steps
     * @return void
     * @throws TransformError
     */
    public function charge(int $steps): void
    {
        $this->evaluation->charge($steps, $this->node->path);
    }

    /**
     * @return TransformLimits
     */
    public function limits(): TransformLimits
    {
        return $this->evaluation->limits();
    }

    /**
     * An error at this call, or at one of its arguments.
     *
     * @param string   $code    E.g. `division_by_zero`
     * @param string   $message
     * @param int|null $index   The argument at fault, if one is
     * @return TransformError
     */
    public function error(string $code, string $message, ?int $index = null): TransformError
    {
        return new TransformError($code, $index === null ? $this->node->path : $this->argument($index)->path, $message);
    }

    /**
     * @param int $index
     * @return ExpressionNode
     */
    private function argument(int $index): ExpressionNode
    {
        if (!isset($this->node->children[$index])) {
            throw new \OutOfRangeException(sprintf('"%s" has no argument %d', $this->definition->name(), $index));
        }

        return $this->node->children[$index];
    }

    /**
     * @param int   $index
     * @param mixed $value
     * @return mixed
     * @throws TransformError
     */
    private function checked(int $index, $value)
    {
        $type = $this->definition->paramType($index);
        if (!TransformTypes::matches($value, $type)) {
            throw $this->error(TransformError::TYPE_MISMATCH, sprintf(
                'Argument %d of "%s" must be %s, not %s',
                $index + 1,
                $this->definition->name(),
                $type,
                TransformTypes::of($value)
            ), $index);
        }

        return $value;
    }
}
