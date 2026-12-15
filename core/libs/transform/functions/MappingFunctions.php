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
 * The Mapping group (Transform doc §4): valueMap, default, pick, omit and merge.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MappingFunctions implements FunctionGroup
{
    /**
     * @return string
     */
    public function name(): string
    {
        return 'mapping';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        $handle = FunctionDefinition::NULL_HANDLE;
        $propagate = FunctionDefinition::NULL_PROPAGATE;

        return [
            new FunctionDefinition('valueMap', ['any', 'object', 'any'], 'any', $handle, 1, [$this, 'valueMap'], false, 2),
            new FunctionDefinition('default', ['any', 'any'], 'any', $handle, 1, fn (FunctionCall $call) => $call->value(0) ?? $call->value(1)),
            new FunctionDefinition('pick', ['object', 'string'], 'object', $propagate, 1, fn (FunctionCall $call) => $this->keep($call, true), true, 1),
            new FunctionDefinition('omit', ['object', 'string'], 'object', $propagate, 1, fn (FunctionCall $call) => $this->keep($call, false), true, 1),
            new FunctionDefinition('merge', ['object'], 'object', $handle, 1, [$this, 'merge'], true, 1),
        ];
    }

    /**
     * valueMap(value, table, default?): the table's entry for the value, else the default (null when not given).
     * The value is a string, integer, boolean or decimal, looked up as its text (`true`, `false`, `12.50`); a null
     * value or a null table gives the default.
     *
     * @param FunctionCall $call
     * @return mixed
     * @throws TransformError When the value is a list or an object
     */
    public function valueMap(FunctionCall $call)
    {
        $default = $call->count() > 2 ? $call->value(2) : null;
        $value = $call->value(0);
        $table = $call->value(1);
        if ($value === null || $table === null) {
            return $default;
        }
        if (is_bool($value)) {
            $key = $value ? 'true' : 'false';
        } elseif ($value instanceof Decimal) {
            $key = $value->digits();
        } elseif (is_string($value) || is_int($value)) {
            $key = (string) $value;
        } else {
            throw $call->error(TransformError::TYPE_MISMATCH, 'valueMap looks up a string, number or boolean', 0);
        }

        return array_key_exists($key, $table) ? $table[$key] : $default;
    }

    /**
     * pick(object, keys...) keeps only those keys, omit(object, keys...) drops them.
     *
     * @param FunctionCall $call
     * @param bool         $keep True to keep the keys, false to drop them
     * @return array
     */
    private function keep(FunctionCall $call, bool $keep): array
    {
        $object = $call->value(0);
        $call->charge(count($object));
        $keys = array_map('strval', array_slice($call->values(), 1));
        $result = [];
        foreach ($object as $key => $value) {
            if (in_array((string) $key, $keys, true) === $keep) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * merge(objects...): the objects' keys in one object, shallow; a later object wins; nulls are skipped.
     *
     * @param FunctionCall $call
     * @return array
     */
    public function merge(FunctionCall $call): array
    {
        $result = [];
        foreach ($call->values() as $object) {
            $call->charge(count($object ?? []));
            foreach ($object ?? [] as $key => $value) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
