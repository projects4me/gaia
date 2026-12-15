<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * Reads a field from the input context (Transform doc §2.1, §3; Transform D-006)
 * and turns it into a language value: a missing field is null, a list item is
 * reached by its index (`items.0`), an object `{"decimal": "12.50"}` is a
 * decimal, a whole float is an integer and any other float is a decimal of its
 * shortest form. No list in it may pass the list length limit.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ContextValue
{
    /**
     * @param array           $context
     * @param string[]        $segments The field path's names
     * @param string          $path     The field node's path, for errors
     * @param TransformLimits $limits
     * @return mixed
     * @throws TransformError
     */
    public static function read(array $context, array $segments, string $path, TransformLimits $limits)
    {
        $value = $context;
        foreach ($segments as $segment) {
            if ($value instanceof \stdClass) {
                $value = (array) $value;
            }
            if (!is_array($value) || self::isDecimal($value)) {
                return null;
            }
            if (array_is_list($value) && $value !== []) {
                $value = preg_match('/^(0|[1-9][0-9]*)$/D', $segment) === 1 ? ($value[(int) $segment] ?? null) : null;
            } else {
                $value = array_key_exists($segment, $value) ? $value[$segment] : null;
            }
        }

        return self::normalise($value, $path, $limits);
    }

    /**
     * @param mixed           $value
     * @param string          $path
     * @param TransformLimits $limits
     * @return mixed
     * @throws TransformError
     */
    public static function normalise($value, string $path, TransformLimits $limits)
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_float($value)) {
            return self::number($value, $path);
        }
        if (is_int($value) && abs($value) > TransformTypes::MAX_INTEGER) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'An integer must be within ±2^53');
        }
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'The field is not valid UTF-8');
        }
        if (!is_array($value)) {
            if ($value !== null && !is_string($value) && !is_int($value) && !is_bool($value) && !$value instanceof Decimal) {
                throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'The field is not a JSON value');
            }

            return $value;
        }
        if (self::isDecimal($value)) {
            return Decimal::of($value['decimal']);
        }
        if (array_is_list($value) && count($value) > $limits->maxListLength()) {
            throw new TransformError(
                TransformError::LIMIT_EXCEEDED,
                $path,
                sprintf('The list has more than %d items', $limits->maxListLength())
            );
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::normalise($item, $path, $limits);
        }

        return $value;
    }

    /**
     * @param array $value
     * @return bool Whether an object is a decimal written as `{"decimal": "..."}`
     */
    private static function isDecimal(array $value): bool
    {
        return count($value) === 1 && array_key_exists('decimal', $value) && Decimal::isValid($value['decimal']);
    }

    /**
     * @param float  $value
     * @param string $path
     * @return int|Decimal
     * @throws TransformError
     */
    private static function number(float $value, string $path)
    {
        if (floor($value) === $value && abs($value) <= TransformTypes::MAX_INTEGER) {
            return (int) $value;
        }
        if (!is_finite($value)) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'The number is not finite');
        }
        $digits = self::plainDigits($value);
        if (!Decimal::isValid($digits)) {
            throw new TransformError(TransformError::TYPE_MISMATCH, $path, 'The number cannot be held exactly');
        }

        return Decimal::of($digits);
    }

    /**
     * The shortest digits that read back as the float, without an exponent
     * (1.0E-7 becomes 0.0000001), whatever `serialize_precision` is set to.
     *
     * @param float $value
     * @return string
     */
    private static function plainDigits(float $value): string
    {
        $shortest = sprintf('%.17G', $value);
        for ($precision = 1; $precision <= 17; $precision++) {
            $candidate = sprintf('%.' . $precision . 'G', $value);
            if ((float) $candidate === $value) {
                $shortest = $candidate;
                break;
            }
        }
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:E([+-]?\d+))?$/D', $shortest, $parts) !== 1) {
            return $shortest;
        }
        $sign = $parts[1];
        $digits = $parts[2] . ($parts[3] ?? '');
        $point = strlen($parts[2]) + (int) ($parts[4] ?? 0);
        if ($point <= 0) {
            $plain = '0.' . str_repeat('0', -$point) . $digits;
        } elseif ($point >= strlen($digits)) {
            $plain = $digits . str_repeat('0', $point - strlen($digits));
        } else {
            $plain = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        $plain = ltrim($plain, '0');
        $plain = ($plain === '' || $plain[0] === '.') ? '0' . $plain : $plain;
        if (str_contains($plain, '.')) {
            $plain = rtrim(rtrim($plain, '0'), '.');
        }

        return $sign . $plain;
    }
}
