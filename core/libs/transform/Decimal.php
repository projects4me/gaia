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
}
