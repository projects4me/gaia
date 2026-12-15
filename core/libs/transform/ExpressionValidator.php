<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * Checks a JSON expression tree against the language and the catalog
 * (Transform doc §2, §5; Transform D-002) and returns it as ExpressionNodes:
 *
 * - a string, boolean, null or integer (within ±2^53) is a literal; a number
 *   with a fraction must be written `{"decimal": "12.50"}`;
 * - `{"field": "a.b"}` is a field reference;
 * - `{"<function>": [arguments]}` is a call of a catalog function with an
 *   argument count and argument types its signature allows;
 * - a JSON array is a list of expressions; an object with no key or several
 *   keys is an object whose values are expressions, and `{"object": {...}}`
 *   writes any object, including one with a single key;
 * - the tree has at most `maxNodes` nodes.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ExpressionValidator
{
    /**
     * A field path: names joined by dots, none of them empty or holding whitespace.
     */
    private const FIELD_PATTERN = '/^[^.\s]+(\.[^.\s]+)*$/uD';

    /**
     * @var TransformCatalog
     */
    private $catalog;

    /**
     * @var TransformLimits
     */
    private $limits;

    /**
     * @var int
     */
    private $nodes = 0;

    /**
     * @param TransformCatalog $catalog
     * @param TransformLimits  $limits
     */
    public function __construct(TransformCatalog $catalog, TransformLimits $limits)
    {
        $this->catalog = $catalog;
        $this->limits = $limits;
    }

    /**
     * @param mixed $expression     The decoded JSON tree (objects as associative arrays)
     * @param int   $catalogVersion The catalog version it was written against
     * @return ExpressionNode
     * @throws TransformError
     */
    public function validate($expression, int $catalogVersion): ExpressionNode
    {
        if (!$this->catalog->knows($catalogVersion)) {
            throw new TransformError(
                TransformError::UNKNOWN_CATALOG_VERSION,
                '',
                sprintf('Catalog version %d is not known to this server', $catalogVersion)
            );
        }
        $this->nodes = 0;

        return $this->node($expression, '');
    }

    /**
     * @param mixed  $value
     * @param string $base The path of the place the node sits in
     * @return ExpressionNode
     * @throws TransformError
     */
    private function node($value, string $base): ExpressionNode
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_array($value) && count($value) === 1 && !array_is_list($value)) {
            $key = (string) array_key_first($value);

            return $this->form($key, $value[array_key_first($value)], ExpressionNode::childPath($base, $key));
        }
        if (is_array($value) && array_is_list($value)) {
            $this->count($base);

            return new ExpressionNode(ExpressionNode::LIST, null, $this->children($value, $base), $base);
        }
        if (is_array($value)) {
            $this->count($base);

            return new ExpressionNode(ExpressionNode::OBJECT, null, $this->children($value, $base), $base);
        }
        $this->count($base);

        return new ExpressionNode(ExpressionNode::LITERAL, $this->scalar($value, $base), [], $base);
    }

    /**
     * A one-key object: a field reference, a decimal, a wrapped object or a call.
     *
     * @param string $key
     * @param mixed  $argument
     * @param string $path
     * @return ExpressionNode
     * @throws TransformError
     */
    private function form(string $key, $argument, string $path): ExpressionNode
    {
        $this->count($path);
        if ($argument instanceof \stdClass) {
            $argument = (array) $argument;
        }
        switch ($key) {
            case 'field':
                if (!is_string($argument) || preg_match(self::FIELD_PATTERN, $argument) !== 1) {
                    throw self::invalid($path, 'A field reference must be a dotted path such as "issue.name"');
                }

                return new ExpressionNode(ExpressionNode::FIELD, explode('.', $argument), [], $path);
            case 'decimal':
                if (!Decimal::isValid($argument)) {
                    throw self::invalid($path, 'A decimal must be a string such as "12.50"');
                }

                return new ExpressionNode(ExpressionNode::LITERAL, Decimal::of($argument), [], $path);
            case 'object':
                if (!is_array($argument) || ($argument !== [] && array_is_list($argument))) {
                    throw self::invalid($path, '"object" must hold a JSON object');
                }

                return new ExpressionNode(ExpressionNode::OBJECT, null, $this->children($argument, $path), $path);
        }

        return $this->call($key, $argument, $path);
    }

    /**
     * @param string $name
     * @param mixed  $arguments
     * @param string $path
     * @return ExpressionNode
     * @throws TransformError
     */
    private function call(string $name, $arguments, string $path): ExpressionNode
    {
        $definition = $this->catalog->get($name);
        if ($definition === null) {
            throw new TransformError(TransformError::UNKNOWN_FUNCTION, $path, sprintf('Unknown function "%s"', $name));
        }
        if (!is_array($arguments) || !array_is_list($arguments)) {
            throw self::invalid($path, sprintf('The arguments of "%s" must be a JSON array', $name));
        }
        if (!$definition->acceptsCount(count($arguments))) {
            $max = $definition->maxArgs();
            throw new TransformError(TransformError::ARITY_MISMATCH, $path, sprintf(
                '"%s" takes %s arguments, not %d',
                $name,
                $max === $definition->minArgs() ? $max : $definition->minArgs() . ' to ' . ($max ?? 'any number of'),
                count($arguments)
            ));
        }
        $children = $this->children($arguments, $path);
        foreach ($children as $index => $child) {
            $type = $definition->paramType($index);
            $known = self::knownType($child);
            if (!TransformTypes::overlaps($known, $type)) {
                throw new TransformError(TransformError::TYPE_MISMATCH, $child->path, sprintf(
                    'Argument %d of "%s" must be %s, not %s',
                    $index + 1,
                    $name,
                    $type,
                    $known
                ));
            }
        }

        return new ExpressionNode(ExpressionNode::CALL, $definition, $children, $path);
    }

    /**
     * @param array  $values
     * @param string $base
     * @return array<int|string, ExpressionNode>
     * @throws TransformError
     */
    private function children(array $values, string $base): array
    {
        $list = array_is_list($values);
        $children = [];
        foreach ($values as $key => $value) {
            $step = $list ? $key : (string) $key;
            $children[$step] = $this->node($value, ExpressionNode::childPath($base, $step));
        }

        return $children;
    }

    /**
     * @param mixed  $value
     * @param string $path
     * @return mixed
     * @throws TransformError
     */
    private function scalar($value, string $path)
    {
        if (is_float($value) && floor($value) === $value) {
            $value = abs($value) <= TransformTypes::MAX_INTEGER ? (int) $value : $value;
        }
        if (is_int($value) && abs($value) > TransformTypes::MAX_INTEGER) {
            throw self::invalid($path, 'An integer must be within ±2^53');
        }
        if (is_float($value) && floor($value) === $value) {
            throw self::invalid($path, 'An integer must be within ±2^53');
        }
        if (is_float($value)) {
            throw self::invalid($path, 'A number with a fraction must be written as {"decimal": "..."}');
        }
        if ($value !== null && !is_string($value) && !is_int($value) && !is_bool($value)) {
            throw self::invalid($path, 'Not a JSON value');
        }
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            throw self::invalid($path, 'A string must be valid UTF-8');
        }

        return $value;
    }

    /**
     * The type a node is known to have before evaluation.
     *
     * @param ExpressionNode $node
     * @return string
     */
    private static function knownType(ExpressionNode $node): string
    {
        switch ($node->kind) {
            case ExpressionNode::LITERAL:
                return TransformTypes::of($node->value);
            case ExpressionNode::CALL:
                return $node->value->returns();
            case ExpressionNode::LIST:
            case ExpressionNode::OBJECT:
                return $node->children === [] ? 'list|object' : $node->kind;
        }

        return 'any';
    }

    /**
     * @param string $path
     * @return void
     * @throws TransformError
     */
    private function count(string $path): void
    {
        $this->nodes++;
        if ($this->nodes > $this->limits->maxNodes()) {
            throw new TransformError(
                TransformError::LIMIT_EXCEEDED,
                $path,
                sprintf('The expression has more than %d nodes', $this->limits->maxNodes())
            );
        }
    }

    /**
     * @param string $path
     * @param string $message
     * @return TransformError
     */
    private static function invalid(string $path, string $message): TransformError
    {
        return new TransformError(TransformError::INVALID_EXPRESSION, $path, $message);
    }
}
