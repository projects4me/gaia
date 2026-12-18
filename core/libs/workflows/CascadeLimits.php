<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;

/**
 * The limits of workflow cascades (Workflows D-003): how deep runs started by
 * other runs may nest and how many runs a chain may create, resolved through
 * the limits catalog (Limits D-003); the run step cap and the chain window
 * are read from config/workflows.php.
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
     * The effective maximum depth (chain.maxDepth), between 0 and SYSTEM_MAX_DEPTH: the catalog's value, a workflow's
     * own override when its scope is given.
     *
     * @param  LimitScope|null $scope
     * @return int
     */
    public static function maxDepth(?LimitScope $scope = null)
    {
        return (int) LimitResolver::fromConfig()->effective('chain.maxDepth', $scope);
    }

    /**
     * A depth as the guard applies it: the default when it is not a whole number, at most SYSTEM_MAX_DEPTH.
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
     * The runs a chain may create within the window (chain.runsPer10Minutes).
     *
     * @param  LimitScope|null $scope
     * @return int
     */
    public static function chainBudget(?LimitScope $scope = null)
    {
        return (int) LimitResolver::fromConfig()->effective('chain.runsPer10Minutes', $scope);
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
