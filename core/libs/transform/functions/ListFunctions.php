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

/**
 * The Lists group (Transform doc §4): map, filter, first, last, count, sum,
 * distinct, sort and flatten. Every list is bounded by the list cap, which the
 * evaluator checks on each list a function returns; map and filter evaluate
 * their expression once per item with `item` and `index` added to the context.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ListFunctions implements FunctionGroup
{
    /**
     * @return string
     */
    public function name(): string
    {
        return 'lists';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        $propagate = FunctionDefinition::NULL_PROPAGATE;

        return [
            new FunctionDefinition('map', ['list', 'any'], 'list', FunctionDefinition::NULL_HANDLE, 2, [$this, 'map'], false, null, true),
            new FunctionDefinition('filter', ['list', 'any'], 'list', FunctionDefinition::NULL_HANDLE, 2, [$this, 'filter'], false, null, true),
            new FunctionDefinition('first', ['list'], 'any', $propagate, 1, fn (FunctionCall $call) => $call->value(0)[0] ?? null),
            new FunctionDefinition('last', ['list'], 'any', $propagate, 1, fn (FunctionCall $call) => $call->value(0)[count($call->value(0)) - 1] ?? null),
            new FunctionDefinition('count', ['list'], 'integer', $propagate, 1, fn (FunctionCall $call) => count($call->value(0))),
            new FunctionDefinition('sum', ['list'], 'number', $propagate, 2, [$this, 'sum']),
            new FunctionDefinition('distinct', ['list'], 'list', $propagate, 3, [$this, 'distinct']),
            new FunctionDefinition('sort', ['list', 'string'], 'list', $propagate, 3, [$this, 'sort'], false, 1),
            new FunctionDefinition('flatten', ['list'], 'list', $propagate, 2, [$this, 'flatten']),
        ];
    }

    /**
     * map(list, expression): the expression's value for each item.
     *
     * @param FunctionCall $call
     * @return array|null
     */
    public function map(FunctionCall $call): ?array
    {
        $items = $call->value(0);
        if ($items === null) {
            return null;
        }
        $mapped = [];
        foreach ($items as $index => $item) {
            $mapped[] = $call->evaluateWith(1, ['item' => $item, 'index' => $index]);
        }

        return $mapped;
    }

    /**
     * filter(list, condition): the items whose condition is true; a null condition drops the item.
     *
     * @param FunctionCall $call
     * @return array|null
     * @throws TransformError When the condition is neither boolean nor null
     */
    public function filter(FunctionCall $call): ?array
    {
        $items = $call->value(0);
        if ($items === null) {
            return null;
        }
        $kept = [];
        foreach ($items as $index => $item) {
            $keep = $call->evaluateWith(1, ['item' => $item, 'index' => $index]);
            if ($keep !== null && !is_bool($keep)) {
                throw $call->error(TransformError::TYPE_MISMATCH, 'The filter condition must be a boolean', 1);
            }
            if ($keep === true) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * sum(list): the total of the integers and decimals, nulls skipped; an integer unless one item is a decimal.
     *
     * @param FunctionCall $call
     * @return int|Decimal
     * @throws TransformError
     */
    public function sum(FunctionCall $call)
    {
        $items = array_values(array_filter($call->value(0), fn ($item) => $item !== null));
        $call->charge(count($items));
        $total = 0;
        $decimal = null;
        foreach ($items as $item) {
            if ($item instanceof Decimal) {
                $decimal = ($decimal ?? Decimal::of((string) $total))->plus($item);
            } elseif (is_int($item)) {
                $decimal = $decimal === null ? null : $decimal->plus(Decimal::of((string) $item));
                $total = $decimal === null ? $total + $item : $total;
            } else {
                throw $call->error(TransformError::TYPE_MISMATCH, 'sum takes integers and decimals only', 0);
            }
        }

        return $decimal ?? $total;
    }

    /**
     * distinct(list): the first of each set of equal items, equal as canonical JSON (object key order ignored).
     *
     * @param FunctionCall $call
     * @return array
     */
    public function distinct(FunctionCall $call): array
    {
        $call->charge(count($call->value(0)));
        $seen = [];
        $distinct = [];
        foreach ($call->value(0) as $item) {
            $key = json_encode(self::sorted($item), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $distinct[] = $item;
            }
        }

        return $distinct;
    }

    /**
     * sort(list, locale?): ascending and stable; strings in byte order (UTF-8) unless a locale is passed, numbers
     * by value, booleans false first; nulls last. One kind of item only.
     *
     * @param FunctionCall $call
     * @return array
     * @throws TransformError When the items are of mixed kinds or the locale is not available
     */
    public function sort(FunctionCall $call): array
    {
        $items = $call->value(0);
        $call->charge(count($items));
        $present = array_values(array_filter($items, fn ($item) => $item !== null));
        $nulls = array_fill(0, count($items) - count($present), null);
        $kinds = array_unique(array_map(fn ($item) => is_int($item) || $item instanceof Decimal ? 'number' : gettype($item), $present));
        if (count($kinds) > 1 || ($kinds !== [] && !in_array($kinds[array_key_first($kinds)], ['number', 'string', 'boolean'], true))) {
            throw $call->error(TransformError::TYPE_MISMATCH, 'sort takes strings, numbers or booleans of one kind', 0);
        }
        $compare = fn ($left, $right) => self::compare($left, $right);
        if ($call->count() > 1 && $call->value(1) !== null && ($kinds[array_key_first($kinds)] ?? null) === 'string') {
            $compare = $this->collation($call);
        }
        usort($present, $compare);

        return array_merge($present, $nulls);
    }

    /**
     * flatten(list): lists inside the list are spliced in, one level; other items stay.
     *
     * @param FunctionCall $call
     * @return array
     */
    public function flatten(FunctionCall $call): array
    {
        $call->charge(count($call->value(0)));
        $flat = [];
        foreach ($call->value(0) as $item) {
            if (is_array($item) && array_is_list($item)) {
                array_push($flat, ...$item);
            } else {
                $flat[] = $item;
            }
        }

        return $flat;
    }

    /**
     * @param FunctionCall $call
     * @return callable
     * @throws TransformError When the locale is not available on this server
     */
    private function collation(FunctionCall $call): callable
    {
        $locale = $call->value(1);
        $collator = class_exists(\Collator::class) ? \Collator::create($locale) : null;
        if ($collator === null || intl_get_error_code() !== 0) {
            throw $call->error('unsupported_locale', sprintf('The locale "%s" is not available', $locale), 1);
        }

        return fn ($left, $right) => $collator->compare($left, $right);
    }

    /**
     * @param mixed $left
     * @param mixed $right
     * @return int
     */
    private static function compare($left, $right): int
    {
        if (is_string($left)) {
            return strcmp($left, $right) <=> 0;
        }
        if (is_bool($left)) {
            return $left <=> $right;
        }
        if (is_int($left) && is_int($right)) {
            return $left <=> $right;
        }
        $decimal = fn ($number) => $number instanceof Decimal ? $number : Decimal::of((string) $number);

        return $decimal($left)->compareTo($decimal($right));
    }

    /**
     * The value with object keys sorted, so equal values encode the same.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function sorted($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map([self::class, 'sorted'], $value);
    }
}
