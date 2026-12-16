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
 * The Compare group (Transform doc §4): eq, ne, lt, le, gt, ge, in, between.
 *
 * Values compare within one type: string, number (an integer or a decimal,
 * compared by value: `1` equals `1.00`), boolean, date
 * (`YYYY-MM-DD`) and datetime (`YYYY-MM-DDTHH:MM[:SS[.fraction]]` with `Z` or
 * an offset, compared as an instant in UTC). A string of one of those shapes
 * is that type; any other string is a plain string, compared byte by byte.
 * Comparing two different types, or a list or an object, is a type_mismatch
 * error. Null equals only
 * null: `eq` and `ne` handle it, and the ordering functions, `in`'s list and
 * `between` give null for a null argument.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CompareFunctions implements FunctionGroup
{
    private const DATE = '/^(\d{4})-(\d{2})-(\d{2})$/D';

    private const DATETIME = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?(Z|[+-]\d{2}:\d{2})$/D';

    /**
     * @return string
     */
    public function name(): string
    {
        return 'compare';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        $definitions = [
            new FunctionDefinition(
                'eq',
                ['any', 'any'],
                'boolean',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => $this->equals($call, $call->value(0), $call->value(1))
            ),
            new FunctionDefinition(
                'ne',
                ['any', 'any'],
                'boolean',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => !$this->equals($call, $call->value(0), $call->value(1))
            ),
        ];
        $orderings = [
            'lt' => fn (int $order) => $order < 0,
            'le' => fn (int $order) => $order <= 0,
            'gt' => fn (int $order) => $order > 0,
            'ge' => fn (int $order) => $order >= 0,
        ];
        foreach ($orderings as $name => $test) {
            $definitions[] = new FunctionDefinition(
                $name,
                ['any', 'any'],
                'boolean',
                FunctionDefinition::NULL_PROPAGATE,
                1,
                fn (FunctionCall $call) => $test($this->order($call, $call->value(0), $call->value(1)))
            );
        }
        $definitions[] = new FunctionDefinition(
            'in',
            ['any', 'list'],
            'boolean',
            FunctionDefinition::NULL_HANDLE,
            2,
            fn (FunctionCall $call) => $this->contains($call)
        );
        $definitions[] = new FunctionDefinition(
            'between',
            ['any', 'any', 'any'],
            'boolean',
            FunctionDefinition::NULL_PROPAGATE,
            1,
            fn (FunctionCall $call) => $this->order($call, $call->value(0), $call->value(1)) >= 0
                && $this->order($call, $call->value(0), $call->value(2)) <= 0
        );

        return $definitions;
    }

    /**
     * @param FunctionCall $call
     * @param mixed        $left
     * @param mixed        $right
     * @return bool
     */
    private function equals(FunctionCall $call, $left, $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        return $this->order($call, $left, $right) === 0;
    }

    /**
     * @param FunctionCall $call
     * @return bool|null
     */
    private function contains(FunctionCall $call): ?bool
    {
        $list = $call->value(1);
        if ($list === null) {
            return null;
        }
        $value = $call->value(0);
        $found = false;
        foreach ($list as $item) {
            // Every item is checked, so the result does not depend on the item order
            if ($this->equals($call, $value, $item)) {
                $found = true;
            }
        }

        return $found;
    }

    /**
     * @param FunctionCall $call
     * @param mixed        $left  Not null
     * @param mixed        $right Not null
     * @return int Negative, zero or positive
     * @throws TransformError When the values are not of one comparable type
     */
    private function order(FunctionCall $call, $left, $right): int
    {
        [$leftType, $leftKey] = $this->classify($call, $left);
        [$rightType, $rightKey] = $this->classify($call, $right);
        if ($leftType !== $rightType) {
            throw $call->error(
                TransformError::TYPE_MISMATCH,
                sprintf('Cannot compare %s with %s', $leftType, $rightType)
            );
        }

        if ($leftType === 'string') {
            return strcmp($leftKey, $rightKey);
        }

        return $leftType === 'number' ? $leftKey->compare($rightKey) : $leftKey <=> $rightKey;
    }

    /**
     * @param FunctionCall $call
     * @param mixed        $value
     * @return array{0: string, 1: mixed} The comparison type and a key that orders values of it
     */
    private function classify(FunctionCall $call, $value): array
    {
        if (is_bool($value)) {
            return ['boolean', (int) $value];
        }
        if (is_int($value)) {
            return ['number', Decimal::fromInt($value)];
        }
        if ($value instanceof Decimal) {
            return ['number', $value];
        }
        if (!is_string($value)) {
            throw $call->error(TransformError::TYPE_MISMATCH, sprintf(
                'A %s cannot be compared here',
                is_array($value) ? (array_is_list($value) ? 'list' : 'object') : get_debug_type($value)
            ));
        }
        if (preg_match(self::DATE, $value, $parts) === 1) {
            if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw $call->error(TransformError::TYPE_MISMATCH, sprintf('"%s" is not a calendar date', $value));
            }

            return ['date', $value];
        }
        if (preg_match(self::DATETIME, $value, $parts) === 1) {
            return ['datetime', $this->instant($call, $value, $parts)];
        }

        return ['string', $value];
    }

    /**
     * @param FunctionCall $call
     * @param string       $value
     * @param string[]     $parts The DATETIME match
     * @return int[] Seconds since the epoch and nanoseconds
     */
    private function instant(FunctionCall $call, string $value, array $parts): array
    {
        $valid = checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) ($parts[6] ?? 0) <= 59;
        $offset = $parts[8] === 'Z' ? 0 : (int) substr($parts[8], 1, 2) * 3600 + (int) substr($parts[8], 4, 2) * 60;
        $zoneValid = $parts[8] === 'Z' || ((int) substr($parts[8], 1, 2) <= 23 && (int) substr($parts[8], 4, 2) <= 59);
        if (!$valid || !$zoneValid) {
            throw $call->error(TransformError::TYPE_MISMATCH, sprintf('"%s" is not a valid datetime', $value));
        }
        $seconds = gmmktime((int) $parts[4], (int) $parts[5], (int) ($parts[6] ?? 0), (int) $parts[2], (int) $parts[3], (int) $parts[1]);
        $seconds -= ($parts[8][0] === '-' ? -1 : 1) * $offset;

        return [$seconds, (int) str_pad($parts[7] ?? '', 9, '0')];
    }
}
