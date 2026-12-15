<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * One evaluation of a validated tree against a context (Transform doc §5): it
 * counts every node it evaluates against the step limit and checks each list
 * and string a function returns against the list length and output limits.
 * Bindings a function adds (map's item) overlay the context while one of its
 * arguments is evaluated.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class Evaluation
{
    /**
     * @var array[] The context, then one entry per active binding
     */
    private $contexts;

    /**
     * @var TransformLimits
     */
    private $limits;

    /**
     * @var int
     */
    private $steps = 0;

    /**
     * @param array           $context
     * @param TransformLimits $limits
     */
    public function __construct(array $context, TransformLimits $limits)
    {
        $this->contexts = [$context];
        $this->limits = $limits;
    }

    /**
     * @param ExpressionNode $node
     * @return mixed
     * @throws TransformError
     */
    public function evaluate(ExpressionNode $node)
    {
        $this->charge(1, $node->path);
        switch ($node->kind) {
            case ExpressionNode::LITERAL:
                return $node->value;
            case ExpressionNode::FIELD:
                return ContextValue::read(end($this->contexts), $node->value, $node->path, $this->limits);
            case ExpressionNode::LIST:
            case ExpressionNode::OBJECT:
                $values = [];
                foreach ($node->children as $key => $child) {
                    $values[$key] = $this->evaluate($child);
                }

                return $values;
        }

        return $this->call($node);
    }

    /**
     * Evaluate a node with names added to the context.
     *
     * @param ExpressionNode $node
     * @param array          $bindings Context roots to add or replace
     * @return mixed
     * @throws TransformError
     */
    public function evaluateWith(ExpressionNode $node, array $bindings)
    {
        $this->contexts[] = array_replace(end($this->contexts), $bindings);
        try {
            return $this->evaluate($node);
        } finally {
            array_pop($this->contexts);
        }
    }

    /**
     * Count steps against the limit, e.g. for a sort over a list.
     *
     * @param int    $steps
     * @param string $path
     * @return void
     * @throws TransformError
     */
    public function charge(int $steps, string $path): void
    {
        $this->steps += max(0, $steps);
        if ($this->steps > $this->limits->maxSteps()) {
            throw new TransformError(
                TransformError::LIMIT_EXCEEDED,
                $path,
                sprintf('The evaluation took more than %d steps', $this->limits->maxSteps())
            );
        }
    }

    /**
     * @return array The context the evaluation was given, without bindings
     */
    public function context(): array
    {
        return $this->contexts[0];
    }

    /**
     * @return TransformLimits
     */
    public function limits(): TransformLimits
    {
        return $this->limits;
    }

    /**
     * Check a function's result: it must be a language value (null, boolean,
     * integer within ±2^53, UTF-8 string, decimal, list or object), and no list
     * or string in it, however deep, may pass the list length or size limits.
     *
     * @param mixed  $value
     * @param string $path
     * @return void
     * @throws TransformError
     */
    public function checkSize($value, string $path): void
    {
        if (is_array($value)) {
            if (array_is_list($value) && count($value) > $this->limits->maxListLength()) {
                throw new TransformError(
                    TransformError::LIMIT_EXCEEDED,
                    $path,
                    sprintf('The list has more than %d items', $this->limits->maxListLength())
                );
            }
            foreach ($value as $item) {
                $this->checkSize($item, $path);
            }

            return;
        }
        if (is_string($value)) {
            if (strlen($value) > $this->limits->maxOutputBytes()) {
                throw new TransformError(
                    TransformError::LIMIT_EXCEEDED,
                    $path,
                    sprintf('The string is longer than %d bytes', $this->limits->maxOutputBytes())
                );
            }
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'The string is not valid UTF-8');
            }

            return;
        }
        if (is_int($value) && abs($value) > TransformTypes::MAX_INTEGER) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'An integer must be within ±2^53');
        }
        if ($value !== null && !is_bool($value) && !is_int($value) && !$value instanceof Decimal) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'The function returned a value outside the language');
        }
    }

    /**
     * @param ExpressionNode $node
     * @return mixed
     * @throws TransformError
     */
    private function call(ExpressionNode $node)
    {
        /** @var FunctionDefinition $definition */
        $definition = $node->value;
        $call = new FunctionCall($this, $definition, $node);
        if (!$definition->isLazy()) {
            $values = $call->values();
            if ($definition->propagatesNull() && in_array(null, $values, true)) {
                return null;
            }
        }
        try {
            $result = $definition->invoke($call);
        } catch (\ArithmeticError | \TypeError | \ValueError $error) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $node->path, $error->getMessage());
        }
        $this->checkSize($result, $node->path);

        return $result;
    }
}
