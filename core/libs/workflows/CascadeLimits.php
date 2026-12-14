<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The configured limits of workflow cascades (config/workflows.php,
 * Workflows D-003): how deep runs started by other runs may nest, never
 * above the system maximum.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CascadeLimits
{
    /**
     * The depth used when none is configured.
     */
    public const DEFAULT_MAX_DEPTH = 5;

    /**
     * The deepest any configuration may let runs nest.
     */
    public const SYSTEM_MAX_DEPTH = 10;

    /**
     * The runs a chain may create within the window when none is configured.
     */
    public const DEFAULT_CHAIN_BUDGET = 20;

    /**
     * The window, in minutes, of the chain budget when none is configured.
     */
    public const DEFAULT_CHAIN_WINDOW_MINUTES = 10;

    /**
     * The steps a run may take when none is configured.
     */
    public const DEFAULT_MAX_RUN_STEPS = 500;

    /**
     * The configured maximum depth, between 0 and SYSTEM_MAX_DEPTH.
     *
     * @return int
     */
    public static function maxDepth()
    {
        $di = \Phalcon\Di\Di::getDefault();
        $workflows = $di !== null && $di->has('config') ? $di->get('config')->get('workflows') : null;
        $configured = $workflows !== null ? $workflows->get('maxChainDepth') : null;

        return self::capped($configured);
    }

    /**
     * A configured depth as the guard applies it: the default when it is not a
     * whole number, at most SYSTEM_MAX_DEPTH.
     *
     * @param  mixed $configured
     * @return int
     */
    public static function capped($configured)
    {
        $depth = filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($depth === false) {
            return self::DEFAULT_MAX_DEPTH;
        }

        return min($depth, self::SYSTEM_MAX_DEPTH);
    }

    /**
     * The runs a chain may create within the window.
     *
     * @return int
     */
    public static function chainBudget()
    {
        return self::positive(self::setting('chainBudget'), self::DEFAULT_CHAIN_BUDGET);
    }

    /**
     * The window of the chain budget, in minutes.
     *
     * @return int
     */
    public static function chainWindowMinutes()
    {
        return self::positive(self::setting('chainWindowMinutes'), self::DEFAULT_CHAIN_WINDOW_MINUTES);
    }

    /**
     * The most steps one run takes, across its jobs, resumes and timers.
     *
     * @return int
     */
    public static function maxRunSteps()
    {
        return self::positive(self::setting('maxRunSteps'), self::DEFAULT_MAX_RUN_STEPS);
    }

    /**
     * @param  string $key
     * @return mixed
     */
    private static function setting($key)
    {
        $di = \Phalcon\Di\Di::getDefault();
        $workflows = $di !== null && $di->has('config') ? $di->get('config')->get('workflows') : null;

        return $workflows !== null ? $workflows->get($key) : null;
    }

    /**
     * @param  mixed $configured
     * @param  int   $default
     * @return int
     */
    private static function positive($configured, $default)
    {
        $value = filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? $default : $value;
    }
}
