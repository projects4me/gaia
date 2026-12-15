<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * An exact decimal value (Transform doc §3): its digits kept as a string with
 * the scale they were written in, never a binary float. It is written as JSON
 * as `{"decimal": "12.50"}`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class Decimal implements \JsonSerializable
{
    /**
     * An optional minus, an integer part without leading zeros and an optional fraction.
     */
    private const PATTERN = '/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/D';

    /**
     * @var string
     */
    private $digits;

    /**
     * @param string $digits A valid decimal string (see isValid)
     */
    private function __construct(string $digits)
    {
        $this->digits = $digits;
    }

    /**
     * @param mixed $digits
     * @return bool Whether the value is a decimal string, e.g. `12.50` or `-3`
     */
    public static function isValid($digits): bool
    {
        return is_string($digits) && preg_match(self::PATTERN, $digits) === 1;
    }

    /**
     * @param string $digits
     * @return Decimal
     * @throws \InvalidArgumentException When the string is not a decimal
     */
    public static function of(string $digits): Decimal
    {
        if (!self::isValid($digits)) {
            throw new \InvalidArgumentException('Not a decimal: ' . $digits);
        }

        return new self($digits);
    }

    /**
     * @return string The digits as written, e.g. `12.50`
     */
    public function digits(): string
    {
        return $this->digits;
    }

    /**
     * @return array{decimal: string}
     */
    public function jsonSerialize(): array
    {
        return ['decimal' => $this->digits];
    }

    /**
     * The exact sum of two decimals, with the larger scale of the two.
     *
     * @param Decimal $other
     * @return Decimal
     */
    public function plus(Decimal $other): Decimal
    {
        $scale = max($this->scale(), $other->scale());
        $left = $this->scaled($scale);
        $right = $other->scaled($scale);
        if ($left[0] === $right[0]) {
            $sign = $left[0];
            $magnitude = self::addMagnitudes($left[1], $right[1]);
        } elseif (self::compareMagnitudes($left[1], $right[1]) >= 0) {
            $sign = $left[0];
            $magnitude = self::subtractMagnitudes($left[1], $right[1]);
        } else {
            $sign = $right[0];
            $magnitude = self::subtractMagnitudes($right[1], $left[1]);
        }
        $magnitude = str_pad(ltrim($magnitude, '0'), $scale + 1, '0', STR_PAD_LEFT);
        $whole = substr($magnitude, 0, strlen($magnitude) - $scale);
        $fraction = $scale > 0 ? '.' . substr($magnitude, -$scale) : '';
        $negative = $sign === '-' && trim($magnitude, '0') !== '';

        return new self(($negative ? '-' : '') . $whole . $fraction);
    }

    /**
     * @param Decimal $other
     * @return int -1, 0 or 1 as this decimal is less than, equal to or greater than the other
     */
    public function compareTo(Decimal $other): int
    {
        $scale = max($this->scale(), $other->scale());
        $left = $this->scaled($scale);
        $right = $other->scaled($scale);
        $leftZero = trim($left[1], '0') === '';
        $rightZero = trim($right[1], '0') === '';
        if ($leftZero && $rightZero) {
            return 0;
        }
        $leftSign = $leftZero ? '+' : $left[0];
        $rightSign = $rightZero ? '+' : $right[0];
        if ($leftSign !== $rightSign) {
            return $leftSign === '-' ? -1 : 1;
        }
        $order = self::compareMagnitudes($left[1], $right[1]);

        return $leftSign === '-' ? -$order : $order;
    }

    /**
     * @return int The digits after the point
     */
    private function scale(): int
    {
        $point = strpos($this->digits, '.');

        return $point === false ? 0 : strlen($this->digits) - $point - 1;
    }

    /**
     * @param int $scale
     * @return array{0: string, 1: string} The sign and the digits without the point, padded to the scale
     */
    private function scaled(int $scale): array
    {
        $sign = $this->digits[0] === '-' ? '-' : '+';
        $plain = ltrim($this->digits, '-');
        $point = strpos($plain, '.');
        $whole = $point === false ? $plain : substr($plain, 0, $point);
        $fraction = $point === false ? '' : substr($plain, $point + 1);

        return [$sign, $whole . str_pad($fraction, $scale, '0')];
    }

    /**
     * @param string $left  Digits
     * @param string $right Digits
     * @return string
     */
    private static function addMagnitudes(string $left, string $right): string
    {
        $length = max(strlen($left), strlen($right));
        $left = str_pad($left, $length, '0', STR_PAD_LEFT);
        $right = str_pad($right, $length, '0', STR_PAD_LEFT);
        $result = '';
        $carry = 0;
        for ($index = $length - 1; $index >= 0; $index--) {
            $sum = (int) $left[$index] + (int) $right[$index] + $carry;
            $result = ($sum % 10) . $result;
            $carry = intdiv($sum, 10);
        }

        return $carry > 0 ? $carry . $result : $result;
    }

    /**
     * @param string $larger  Digits, not less than the other
     * @param string $smaller Digits
     * @return string
     */
    private static function subtractMagnitudes(string $larger, string $smaller): string
    {
        $smaller = str_pad($smaller, strlen($larger), '0', STR_PAD_LEFT);
        $result = '';
        $borrow = 0;
        for ($index = strlen($larger) - 1; $index >= 0; $index--) {
            $difference = (int) $larger[$index] - (int) $smaller[$index] - $borrow;
            $borrow = $difference < 0 ? 1 : 0;
            $result = ($difference + 10 * $borrow) . $result;
        }

        return $result;
    }

    /**
     * @param string $left  Digits
     * @param string $right Digits
     * @return int
     */
    private static function compareMagnitudes(string $left, string $right): int
    {
        $length = max(strlen($left), strlen($right));

        return strcmp(str_pad($left, $length, '0', STR_PAD_LEFT), str_pad($right, $length, '0', STR_PAD_LEFT)) <=> 0;
    }
}
