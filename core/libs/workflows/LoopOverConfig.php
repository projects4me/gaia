<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The config of a loop over items (Workflows D-012): the value types `loopItems` (an expression resolving to the
 * list, such as `{resource.subtasks}`) and `loopMode` (`sequential`, the default, or `parallel`), the inputs every
 * child run receives (`item`, `index`) and how many child runs a loop keeps in flight.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoopOverConfig
{
    public const ITEMS = 'loopItems';
    public const MODE = 'loopMode';

    /**
     * The types this class checks.
     */
    public const TYPES = [self::ITEMS, self::MODE];

    public const SEQUENTIAL = 'sequential';
    public const PARALLEL = 'parallel';
    public const MODES = [self::SEQUENTIAL, self::PARALLEL];

    /**
     * The inputs a loop passes each child run: the item and its zero-based index. The called trigger declares them.
     */
    public const INPUTS = ['item', 'index'];

    /**
     * The problem with a value of one of TYPES, or null when it is valid.
     *
     * @param  string $name  The config field.
     * @param  string $type
     * @param  mixed  $value
     * @return string|null
     */
    public static function error($name, $type, $value)
    {
        if ($type === self::ITEMS) {
            return is_string($value) && NodeKindCatalog::isExpression($value)
                ? null : "config.{$name} must be an expression resolving to a list, such as {resource.subtasks}.";
        }

        return is_string($value) && in_array($value, self::MODES, true)
            ? null : "config.{$name} must be one of " . implode(', ', self::MODES) . '.';
    }

    /**
     * The loop's mode; sequential when the config names none.
     *
     * @param  array $config
     * @return string
     */
    public static function mode(array $config)
    {
        return ($config['mode'] ?? null) === self::PARALLEL ? self::PARALLEL : self::SEQUENTIAL;
    }

    /**
     * How many child runs the loop keeps in flight: one when sequential; in parallel the config's maxParallel, capped
     * by the system maximum (the cap when the config sets none).
     *
     * @param  array $config
     * @param  int   $cap    RuntimeConfig::loopMaxParallel
     * @return int
     */
    public static function inFlight(array $config, int $cap)
    {
        if (self::mode($config) === self::SEQUENTIAL) {
            return 1;
        }
        $wanted = JoinMode::count(['count' => $config['maxParallel'] ?? null]);

        return max(1, $wanted === 0 ? $cap : min($wanted, $cap));
    }
}
