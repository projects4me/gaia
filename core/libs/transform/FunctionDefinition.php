<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * One catalog function (Transform doc §4, Transform D-004): its name, typed
 * signature, null behaviour, cost weight and implementation.
 *
 * - params: one type per parameter (TransformTypes); with `variadic` the last
 *   one repeats. `minArgs` makes trailing parameters optional.
 * - nullBehaviour `propagate`: any null argument makes the result null and the
 *   implementation is not called; `handle`: the implementation gets the nulls.
 * - lazy: the arguments are not evaluated up front; the implementation
 *   evaluates the ones it needs (if, and, or, coalesce, map, filter).
 * - weight: the function's cost for capacity estimation.
 *
 * The implementation is `callable(FunctionCall $call): mixed`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class FunctionDefinition
{
    /**
     * Any null argument gives null without calling the function.
     */
    public const NULL_PROPAGATE = 'propagate';

    /**
     * The function receives null arguments and decides.
     */
    public const NULL_HANDLE = 'handle';

    /**
     * Keys that are expression forms, so no function may take them as a name.
     */
    public const RESERVED_NAMES = ['field', 'decimal', 'object'];

    /**
     * A function name: a letter, then letters and digits.
     */
    private const NAME_PATTERN = '/^[a-z][A-Za-z0-9]*$/D';

    /**
     * @var string
     */
    private $name;

    /**
     * @var string[]
     */
    private $params;

    /**
     * @var string
     */
    private $returns;

    /**
     * @var string
     */
    private $nullBehaviour;

    /**
     * @var int
     */
    private $weight;

    /**
     * @var callable
     */
    private $implementation;

    /**
     * @var bool
     */
    private $variadic;

    /**
     * @var int
     */
    private $minArgs;

    /**
     * @var bool
     */
    private $lazy;

    /**
     * @param string   $name
     * @param string[] $params         One type per parameter
     * @param string   $returns        The result's type
     * @param string   $nullBehaviour  NULL_PROPAGATE or NULL_HANDLE
     * @param int      $weight         Cost weight, at least 1
     * @param callable $implementation callable(FunctionCall $call): mixed
     * @param bool     $variadic       The last parameter repeats
     * @param int|null $minArgs        Fewest arguments; all parameters when null
     * @param bool     $lazy           Arguments are evaluated by the implementation
     * @throws \LogicException When the definition is not valid
     */
    public function __construct(
        string $name,
        array $params,
        string $returns,
        string $nullBehaviour,
        int $weight,
        callable $implementation,
        bool $variadic = false,
        ?int $minArgs = null,
        bool $lazy = false
    ) {
        $this->name = $name;
        $this->params = array_values($params);
        $this->returns = $returns;
        $this->nullBehaviour = $nullBehaviour;
        $this->weight = $weight;
        $this->implementation = $implementation;
        $this->variadic = $variadic;
        $this->minArgs = $minArgs ?? count($this->params);
        $this->lazy = $lazy;
        $this->check();
    }

    /**
     * @return string
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return int
     */
    public function minArgs(): int
    {
        return $this->minArgs;
    }

    /**
     * @return int|null The most arguments; null when variadic
     */
    public function maxArgs(): ?int
    {
        return $this->variadic ? null : count($this->params);
    }

    /**
     * @param int $count
     * @return bool Whether a call may have this many arguments
     */
    public function acceptsCount(int $count): bool
    {
        $max = $this->maxArgs();

        return $count >= $this->minArgs && ($max === null || $count <= $max);
    }

    /**
     * @param int $index An argument index the function accepts
     * @return string The type that argument must have
     */
    public function paramType(int $index): string
    {
        return $this->params[min($index, count($this->params) - 1)] ?? 'any';
    }

    /**
     * @return string
     */
    public function returns(): string
    {
        return $this->returns;
    }

    /**
     * @return bool
     */
    public function propagatesNull(): bool
    {
        return $this->nullBehaviour === self::NULL_PROPAGATE;
    }

    /**
     * @return bool
     */
    public function isLazy(): bool
    {
        return $this->lazy;
    }

    /**
     * @param FunctionCall $call
     * @return mixed
     */
    public function invoke(FunctionCall $call)
    {
        return ($this->implementation)($call);
    }

    /**
     * The definition as the catalog files write it (everything but the implementation).
     *
     * @return array
     */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'params' => $this->params,
            'variadic' => $this->variadic,
            'minArgs' => $this->minArgs,
            'returns' => $this->returns,
            'nullBehaviour' => $this->nullBehaviour,
            'lazy' => $this->lazy,
            'weight' => $this->weight,
        ];
    }

    /**
     * @return void
     * @throws \LogicException
     */
    private function check(): void
    {
        $problem = null;
        if (preg_match(self::NAME_PATTERN, $this->name) !== 1 || in_array($this->name, self::RESERVED_NAMES, true)) {
            $problem = 'an invalid or reserved name';
        } elseif (array_filter($this->params, fn ($type) => !is_string($type) || !TransformTypes::isValid($type))) {
            $problem = 'an unknown parameter type';
        } elseif (!TransformTypes::isValid($this->returns)) {
            $problem = 'an unknown return type';
        } elseif (!in_array($this->nullBehaviour, [self::NULL_PROPAGATE, self::NULL_HANDLE], true)) {
            $problem = 'an unknown null behaviour';
        } elseif ($this->weight < 1) {
            $problem = 'a weight below 1';
        } elseif ($this->minArgs < 0 || $this->minArgs > count($this->params) || ($this->variadic && $this->params === [])) {
            $problem = 'an invalid argument count';
        }
        if ($problem !== null) {
            throw new \LogicException(sprintf('Transform function "%s" has %s', $this->name, $problem));
        }
    }
}
