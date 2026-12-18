<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * A remote system's rate limit as a connector declares it (Integrations D-011): so many calls per window, with a burst
 * of at most that many calls at once. A token bucket enforces it: it holds at most `burst` tokens and refills
 * `calls / windowSeconds` tokens per second.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RateLimit
{
    /**
     * The largest burst: a bucket counts thousandths of a token in an integer column (RateBuckets).
     */
    public const MAX_BURST = 1000000;

    private int $calls;
    private int $windowSeconds;
    private int $burst;

    /**
     * @param int $calls Calls allowed per window, at least 1
     * @param int $windowSeconds The window, at least 1 s
     * @param int|null $burst The most calls at once, from 1 to MAX_BURST; the calls per window when null
     * @throws \InvalidArgumentException When a value is out of range
     */
    public function __construct(int $calls, int $windowSeconds, ?int $burst = null)
    {
        $burst = $burst ?? $calls;
        if ($calls < 1 || $windowSeconds < 1 || $burst < 1 || $burst > self::MAX_BURST) {
            throw new \InvalidArgumentException(
                'A rate limit needs at least 1 call, a window of at least 1 s and a burst of 1 to ' . self::MAX_BURST . '.'
            );
        }
        $this->calls = $calls;
        $this->windowSeconds = $windowSeconds;
        $this->burst = $burst;
    }

    public function calls(): int
    {
        return $this->calls;
    }

    public function windowSeconds(): int
    {
        return $this->windowSeconds;
    }

    public function burst(): int
    {
        return $this->burst;
    }

    /**
     * @return float Tokens added per second
     */
    public function refillPerSecond(): float
    {
        return $this->calls / $this->windowSeconds;
    }
}
