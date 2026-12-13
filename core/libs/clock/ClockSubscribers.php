<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

/**
 * The clock subscribers Gaia accepts ticks for (Schedules D-002), from
 * `clock.subscribers` in config/clock.php.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ClockSubscribers
{
    /**
     * @var string[]
     */
    private $names;

    /**
     * @param string[]|null $names for tests; null reads the config
     */
    public function __construct(?array $names = null)
    {
        $this->names = array_values(array_map('strval', $names ?? self::configured()));
    }

    /**
     * @param  mixed $name
     * @return bool
     */
    public function has($name): bool
    {
        return is_string($name) && in_array($name, $this->names, true);
    }

    /**
     * @return string[]
     */
    public function names(): array
    {
        return $this->names;
    }

    /**
     * @return string[]
     */
    private static function configured(): array
    {
        $di = \Phalcon\Di\Di::getDefault();
        $clock = $di !== null && $di->has('config') ? $di->get('config')->get('clock') : null;
        $subscribers = $clock !== null ? $clock->get('subscribers') : null;
        if ($subscribers === null) {
            return [];
        }

        return is_array($subscribers) ? $subscribers : $subscribers->toArray();
    }
}
