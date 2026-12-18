<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

/**
 * Turns a projected load into a verdict and its advice (Capacity D-001): a percentage at or above the warn percent
 * (`capacity.warnPercent`) is `near`, above the ceiling (`capacity.ceilingPercent`) `exceeds`, otherwise `fits`. A
 * load on no capacity at all (null percent with work to do) exceeds. The worst check decides the estimate's verdict.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CapacityVerdict
{
    public const FITS = 'fits';

    public const NEAR = 'near';

    public const EXCEEDS = 'exceeds';

    /**
     * Verdicts from best to worst.
     */
    private const ORDER = [self::FITS => 0, self::NEAR => 1, self::EXCEEDS => 2];

    /**
     * @var float
     */
    private $warnPercent;

    /**
     * @var float
     */
    private $ceilingPercent;

    /**
     * @param float $warnPercent At or above this, near
     * @param float $ceilingPercent Above this, exceeds
     */
    public function __construct(float $warnPercent, float $ceilingPercent)
    {
        // A warn level set above the ceiling would never give `near`: it is read as the ceiling.
        $this->warnPercent = min($warnPercent, $ceilingPercent);
        $this->ceilingPercent = $ceilingPercent;
    }

    /**
     * The verdict of one check.
     *
     * @param float|null $percent Null when there is no capacity for the load
     * @return string
     */
    public function of(?float $percent): string
    {
        if ($percent === null || $percent > $this->ceilingPercent) {
            return self::EXCEEDS;
        }

        return $percent >= $this->warnPercent ? self::NEAR : self::FITS;
    }

    /**
     * The worse of two verdicts.
     *
     * @param string $a
     * @param string $b
     * @return string
     */
    public static function worse(string $a, string $b): string
    {
        return self::ORDER[$b] > self::ORDER[$a] ? $b : $a;
    }

    /**
     * The advice for a connector whose calls at the peak hour exceed its rate limit (§6.2).
     *
     * @param string $connector
     * @param float $percent
     * @return string
     */
    public static function quotaAdvice(string $connector, float $percent): string
    {
        return sprintf(
            'The %s calls at the peak hour reach %s%% of its rate limit: batch the calls, or schedule the workflow'
            . ' off-peak.',
            $connector,
            self::format($percent)
        );
    }

    /**
     * The advice for a lane whose load at the peak hour exceeds its capacity (§6.2).
     *
     * @param string $lane
     * @param float|null $percent Null when the lane has no workers
     * @return string
     */
    public static function laneAdvice(string $lane, ?float $percent): string
    {
        $load = $percent === null ? 'has no workers to run it' : 'reaches ' . self::format($percent) . '% of its capacity';

        return sprintf(
            'The %s lane %s at the peak hour: raise its workers, or lower the trigger rate.',
            $lane,
            $load
        );
    }

    /**
     * The advice for database writes at the peak hour above the calibrated write rate.
     *
     * @param float $percent
     * @return string
     */
    public static function writeAdvice(float $percent): string
    {
        return sprintf(
            'The database writes at the peak hour reach %s%% of the calibrated write rate: lower the trigger rate, or'
            . ' schedule the workflow off-peak.',
            self::format($percent)
        );
    }

    /**
     * @param float $percent
     * @return string
     */
    private static function format(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.');
    }
}
