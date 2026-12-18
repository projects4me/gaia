<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * How a job of one kind is retried (Runtime D-003, PP-013): the backoff's base, factor and ceiling, how many attempts
 * a job gets by default and the window from the first attempt after which it is not retried. Their values are the
 * limits of the catalog (RuntimeLimitValues, Limits D-003), with the kind's overrides from the `retry` entry of
 * `config/runtime.php` applied by RuntimeConfig::retry().
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetrySettings
{
    public const DEFAULT_BASE_SECONDS = 2;
    public const DEFAULT_FACTOR = 2.0;
    public const DEFAULT_MAX_BACKOFF_SECONDS = 900;
    public const DEFAULT_MAX_ATTEMPTS = 8;
    public const DEFAULT_WINDOW_SECONDS = 86400;

    /**
     * The most a step's own retry policy may ask for when config/runtime.php sets no limit (Reliability §3).
     */
    public const LIMIT_MAX_ATTEMPTS = 20;
    public const LIMIT_BASE_SECONDS = 3600;
    public const LIMIT_MAX_BACKOFF_SECONDS = 86400;

    /**
     * @var int
     */
    private $baseSeconds;

    /**
     * @var float
     */
    private $factor;

    /**
     * @var int
     */
    private $maxBackoffSeconds;

    /**
     * @var int
     */
    private $maxAttempts;

    /**
     * @var int
     */
    private $windowSeconds;

    /**
     * Values that are missing or out of range fall back to the fallback's values, or to the defaults when there is
     * none, so a bad environment variable or kind override never stops the queue. The defaults live only here.
     *
     * @param array $settings baseSeconds, factor (at least 1), maxBackoffSeconds, maxAttempts, windowSeconds
     * @param RetrySettings|null $fallback The settings a missing or invalid value falls back to (a kind's overrides
     *                                     fall back to the configured settings)
     */
    public function __construct(array $settings = [], ?RetrySettings $fallback = null)
    {
        $this->baseSeconds = self::positive(
            $settings['baseSeconds'] ?? null,
            $fallback ? $fallback->baseSeconds : self::DEFAULT_BASE_SECONDS
        );
        $this->maxBackoffSeconds = self::positive(
            $settings['maxBackoffSeconds'] ?? null,
            $fallback ? $fallback->maxBackoffSeconds : self::DEFAULT_MAX_BACKOFF_SECONDS
        );
        $this->maxAttempts = self::positive(
            $settings['maxAttempts'] ?? null,
            $fallback ? $fallback->maxAttempts : self::DEFAULT_MAX_ATTEMPTS
        );
        $this->windowSeconds = self::positive(
            $settings['windowSeconds'] ?? null,
            $fallback ? $fallback->windowSeconds : self::DEFAULT_WINDOW_SECONDS
        );
        $factor = filter_var($settings['factor'] ?? null, FILTER_VALIDATE_FLOAT);
        $this->factor = ($factor === false || $factor < 1)
            ? ($fallback ? $fallback->factor : self::DEFAULT_FACTOR)
            : (float) $factor;
    }

    /**
     * The longest wait before the retry that follows this attempt, in seconds: base × factor^(attempt − 1), at most
     * the ceiling. The actual wait is drawn between 0 and this (full jitter).
     *
     * @param int $attempt The attempt that failed, from 1
     * @return float
     */
    public function backoffCeilingSeconds(int $attempt): float
    {
        $exponent = max(0, $attempt - 1);
        // Stop multiplying once past the ceiling, so a large attempt number cannot overflow.
        $ceiling = (float) $this->baseSeconds;
        for ($i = 0; $i < $exponent && $ceiling < $this->maxBackoffSeconds; $i++) {
            $ceiling *= $this->factor;
        }

        return min($ceiling, (float) $this->maxBackoffSeconds);
    }

    /**
     * @return int
     */
    public function baseSeconds(): int
    {
        return $this->baseSeconds;
    }

    /**
     * @return float
     */
    public function factor(): float
    {
        return $this->factor;
    }

    /**
     * @return int
     */
    public function maxBackoffSeconds(): int
    {
        return $this->maxBackoffSeconds;
    }

    /**
     * How many attempts a job of the kind gets when it is queued without its own maxAttempts.
     *
     * @return int
     */
    public function maxAttempts(): int
    {
        return $this->maxAttempts;
    }

    /**
     * How long after its first attempt a job may still be retried, in seconds.
     *
     * @return int
     */
    public function windowSeconds(): int
    {
        return $this->windowSeconds;
    }

    /**
     * @param mixed $value
     * @param int $default
     * @return int
     */
    private static function positive($value, int $default): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $number === false ? $default : $number;
    }
}
