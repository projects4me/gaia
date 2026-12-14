<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * How many branches a join waits for before its path goes on (Process Platform — Workflow and BPM engine §4.2): all
 * of its incoming branches, any one of them, or `count` of them (mode `n`). Branches that arrive after the join went
 * on are absorbed.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JoinMode
{
    public const ALL = 'all';
    public const ANY = 'any';
    public const N = 'n';

    public const MODES = [self::ALL, self::ANY, self::N];

    /**
     * How many arrivals a join needs before it goes on.
     *
     * @param  array $config   The join's config: mode, and count for mode `n`.
     * @param  int   $incoming How many edges lead into the join.
     * @return int
     */
    public static function needed(array $config, $incoming)
    {
        $mode = isset($config['mode']) ? $config['mode'] : self::ALL;
        if ($mode === self::ANY) {
            return 1;
        }
        if ($mode === self::N) {
            return self::count($config);
        }

        return (int) $incoming;
    }

    /**
     * The count a join in mode `n` is set to; 0 when it is not a whole number from 1.
     *
     * @param  array $config
     * @return int
     */
    public static function count(array $config)
    {
        $count = isset($config['count']) ? $config['count'] : null;
        if (is_int($count)) {
            return $count >= 1 ? $count : 0;
        }
        if (is_string($count) && preg_match('/^[1-9][0-9]*$/', $count)) {
            return (int) $count;
        }

        return 0;
    }

    /**
     * What is wrong with a join's mode and count together, null when nothing is.
     *
     * @param  array $config
     * @return string|null
     */
    public static function error(array $config)
    {
        $mode = isset($config['mode']) ? $config['mode'] : null;
        if ($mode === self::N && self::count($config) === 0) {
            return 'config.count is required for a join in mode n.';
        }
        if ($mode !== self::N && isset($config['count']) && $config['count'] !== '') {
            return 'config.count is a setting of a join in mode n only.';
        }

        return null;
    }
}
