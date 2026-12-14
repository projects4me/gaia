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
}
