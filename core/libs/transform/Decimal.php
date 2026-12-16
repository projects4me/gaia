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
     * The longest decimal string accepted or produced; bounds bcmath's work per call.
     */
    public const MAX_LENGTH = 100;

    public const DOWN = 'down';

    public const UP = 'up';

    public const HALF_UP = 'halfUp';

    public const HALF_EVEN = 'halfEven';

    /**
     * The rounding modes.
     */
    public const MODES = [self::HALF_UP, self::HALF_EVEN, self::DOWN, self::UP];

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
        return is_string($digits) && strlen($digits) <= self::MAX_LENGTH && preg_match(self::PATTERN, $digits) === 1;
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

        return self::result($digits);
    }

    /**
     * @param int $value
     * @return Decimal The integer as a decimal of scale 0
     */
    public static function fromInt(int $value): Decimal
    {
        return new self((string) $value);
    }

    /**
     * @return int Digits after the point, as written
     */
    public function scale(): int
    {
        $point = strpos($this->digits, '.');

        return $point === false ? 0 : strlen($this->digits) - $point - 1;
    }

    /**
     * @return bool
     */
    public function isZero(): bool
    {
        return bccomp($this->digits, '0', $this->scale()) === 0;
    }

    /**
     * @return bool Whether the value has no fraction (`12.00` is whole)
     */
    public function isWhole(): bool
    {
        return bccomp($this->digits, bcadd($this->digits, '0', 0), $this->scale()) === 0;
    }

    /**
     * @param Decimal $other
     * @return int -1, 0 or 1 by value, whatever the scales
     */
    public function compare(Decimal $other): int
    {
        return bccomp($this->digits, $other->digits, max($this->scale(), $other->scale()));
    }

    /**
     * @return Decimal The absolute value, same scale
     */
    public function abs(): Decimal
    {
        return new self(ltrim($this->digits, '-'));
    }

    /**
     * @param Decimal $other
     * @return Decimal The exact sum, at the larger scale
     */
    public function add(Decimal $other): Decimal
    {
        $scale = max($this->scale(), $other->scale());

        return self::result(bcadd($this->digits, $other->digits, $scale));
    }

    /**
     * @param Decimal $other
     * @return Decimal The exact difference, at the larger scale
     */
    public function subtract(Decimal $other): Decimal
    {
        $scale = max($this->scale(), $other->scale());

        return self::result(bcsub($this->digits, $other->digits, $scale));
    }

    /**
     * @param Decimal $other
     * @return Decimal The exact product, at the sum of the scales
     * @throws \OverflowException When the product would pass MAX_LENGTH characters
     */
    public function multiply(Decimal $other): Decimal
    {
        if (strlen($this->digits) + strlen($other->digits) > self::MAX_LENGTH) {
            throw new \OverflowException('The product is too long');
        }
        return self::result(bcmul($this->digits, $other->digits, $this->scale() + $other->scale()));
    }

    /**
     * @param Decimal $other Not zero
     * @param int     $scale The scale of the quotient
     * @return Decimal The quotient rounded half up (ties away from zero) to the scale
     * @throws \DivisionByZeroError When the divisor is zero
     */
    public function divide(Decimal $other, int $scale): Decimal
    {
        if ($other->isZero()) {
            throw new \DivisionByZeroError('Division by zero');
        }
        // One digit more than asked, cut off: enough to decide a half-up round
        $quotient = self::result(bcdiv($this->digits, $other->digits, $scale + 1));

        return $quotient->round($scale, self::HALF_UP);
    }

    /**
     * Round to a scale. `down` is toward zero and `up` away from it; halves go
     * away from zero (`halfUp`) or to the even neighbour (`halfEven`). A scale
     * at or above the value's own only pads zeros.
     *
     * @param int    $scale
     * @param string $mode  One of MODES
     * @return Decimal
     * @throws \InvalidArgumentException For an unknown mode
     */
    public function round(int $scale, string $mode): Decimal
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Unknown rounding mode: ' . $mode);
        }
        if ($scale >= $this->scale()) {
            return self::result(bcadd($this->digits, '0', $scale));
        }
        $cut = bcadd($this->digits, '0', $scale);
        $rest = bcsub($this->digits, $cut, $this->scale());
        if (bccomp($rest, '0', $this->scale()) === 0) {
            return self::result($cut);
        }
        $step = ltrim($this->digits, '-') === $this->digits ? '1' : '-1';
        $unit = bcdiv($step, bcpow('10', (string) $scale, 0), $scale);
        $half = bccomp(ltrim($rest, '-'), bcdiv('5', bcpow('10', (string) ($scale + 1), 0), $scale + 1), $this->scale());
        $odd = (int) substr(str_replace('.', '', $cut), -1) % 2 === 1;
        $away = [
            self::DOWN => false,
            self::UP => true,
            self::HALF_UP => $half >= 0,
            self::HALF_EVEN => $half > 0 || ($half === 0 && $odd),
        ][$mode];

        return self::result($away ? bcadd($cut, $unit, $scale) : $cut);
    }

    /**
     * @param string $digits bcmath output, which may be `-0.00`
     * @return Decimal
     */
    private static function result(string $digits): Decimal
    {
        return new self(preg_match('/^-0(\.0+)?$/D', $digits) === 1 ? substr($digits, 1) : $digits);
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
     * @param Decimal $other
     * @return Decimal The exact sum, at the larger scale (same as add)
     */
    public function plus(Decimal $other): Decimal
    {
        return $this->add($other);
    }

    /**
     * @param Decimal $other
     * @return int -1, 0 or 1 by value (same as compare)
     */
    public function compareTo(Decimal $other): int
    {
        return $this->compare($other);
    }
}
