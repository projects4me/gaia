<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Schedules;

/**
 * The registry of the named schedules Hermes ticks for Gaia, read from
 * app/metadata/schedules.php: what each schedule is for and its interval
 * (Schedules D-001). The file is loaded once per request and shared; tests
 * pass their own definitions. Definitions are validated when the registry is
 * built.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Schedules
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleRegistry
{
    /**
     * The registry file, relative to APP_PATH.
     */
    public const FILE = '/app/metadata/schedules.php';

    /**
     * The definitions loaded from the file, shared for the request.
     *
     * @var array|null
     */
    private static $loaded = null;

    /**
     * Schedule definitions by name.
     *
     * @var array
     */
    private $schedules;

    /**
     * @param  array|null $schedules definitions by name; null reads the registry file
     * @throws \UnexpectedValueException when a definition has no positive whole interval
     */
    public function __construct(?array $schedules = null)
    {
        $this->schedules = $schedules === null ? self::load() : $schedules;
        foreach ($this->schedules as $name => $definition) {
            self::validate((string) $name, (array) $definition);
        }
    }

    /**
     * Whether the registry records the schedule.
     *
     * @param  mixed $name
     * @return bool
     */
    public function has($name)
    {
        return is_string($name) && isset($this->schedules[$name]);
    }

    /**
     * The schedule's interval in seconds.
     *
     * @param  string $name
     * @return int
     * @throws \OutOfBoundsException when the registry does not record the schedule
     */
    public function interval($name)
    {
        if (!$this->has($name)) {
            throw new \OutOfBoundsException("Unknown schedule '{$name}'");
        }

        return (int) $this->schedules[$name]['interval'];
    }

    /**
     * The class that runs the schedule's ticks, or null when it names none.
     *
     * @param  string $name
     * @return string|null
     * @throws \OutOfBoundsException when the registry does not record the schedule
     */
    public function handler($name)
    {
        if (!$this->has($name)) {
            throw new \OutOfBoundsException("Unknown schedule '{$name}'");
        }
        $class = $this->schedules[$name]['handler'] ?? null;

        return is_string($class) && $class !== '' ? ltrim($class, '\\') : null;
    }

    /**
     * The names of the recorded schedules, in registry order.
     *
     * @return string[]
     */
    public function names()
    {
        return array_map('strval', array_keys($this->schedules));
    }

    /**
     * @return array
     */
    private static function load()
    {
        if (self::$loaded === null) {
            self::$loaded = require APP_PATH . self::FILE;
        }

        return self::$loaded;
    }

    /**
     * Checks one definition: the interval is a positive whole number of seconds.
     *
     * @param  string $name
     * @param  array  $definition
     * @throws \UnexpectedValueException
     */
    private static function validate($name, array $definition)
    {
        $interval = $definition['interval'] ?? null;
        if (!is_int($interval) || $interval <= 0) {
            throw new \UnexpectedValueException("Schedule '{$name}' needs a positive whole interval in seconds");
        }
    }
}
