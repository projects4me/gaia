<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

use Gaia\MVC\Models\Setting;

/**
 * The system layer of the limits (Limits D-001): the saved values of the Settings group `limits`, as a map of key =>
 * raw value with empty values left out. They are cached per process for CACHE_SECONDS, so long-running workers pick
 * up a Settings change without a restart.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SystemLimitValues
{
    /**
     * The Settings group that holds the system layer.
     */
    public const GROUP = 'limits';

    /**
     * How long the values are kept before they are read again.
     */
    public const CACHE_SECONDS = 30;

    /**
     * @var array|null The cached values, shared by every instance in the process
     */
    private static ?array $cached = null;

    /**
     * @var float When the cached values were read
     */
    private static float $loadedAt = 0.0;

    /**
     * @var callable(): float
     */
    private $now;

    /**
     * @param callable|null $now Seconds since the epoch; defaults to microtime(true)
     */
    public function __construct(?callable $now = null)
    {
        $this->now = $now ?? static function (): float {
            return microtime(true);
        };
    }

    /**
     * The saved values, key => raw value, read at most every CACHE_SECONDS.
     *
     * @return array
     */
    public function values(): array
    {
        $now = ($this->now)();
        if (self::$cached === null || $now - self::$loadedAt >= self::CACHE_SECONDS) {
            self::$cached = $this->load();
            self::$loadedAt = $now;
        }

        return self::$cached;
    }

    /**
     * Drop the cached values, so the next read sees a change saved in this process.
     *
     * @return void
     */
    public static function forget(): void
    {
        self::$cached = null;
    }

    /**
     * Read the `limits` rows.
     *
     * @return array
     */
    protected function load(): array
    {
        $values = [];
        $rows = Setting::find([
            'conditions' => 'groupName = :group: AND deleted = false',
            'bind' => ['group' => self::GROUP],
        ]);
        foreach ($rows as $row) {
            if ($row->settingValue !== null && trim((string) $row->settingValue) !== '') {
                $values[(string) $row->name] = (string) $row->settingValue;
            }
        }

        return $values;
    }
}
