<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

/**
 * The retention limits read from config/retention.php (PP-007): the batch size, the time budget of one cleanup and
 * each target's period in days. A missing or invalid value falls back to its default.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionSettings
{
    public const DEFAULT_BATCH_SIZE = 1000;

    public const DEFAULT_TIME_BUDGET_SECONDS = 120;

    /**
     * @var array
     */
    private $config;

    /**
     * @param array $config The `retention` entry of the settings.
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    /**
     * @return RetentionSettings
     */
    public static function fromSettings(): RetentionSettings
    {
        global $settings;
        $retention = $settings->retention ?? null;
        if (is_object($retention) && method_exists($retention, 'toArray')) {
            $retention = $retention->toArray();
        }

        return new self(is_array($retention) ? $retention : []);
    }

    /**
     * @return int
     */
    public function batchSize(): int
    {
        return self::positive($this->config['batchSize'] ?? null, self::DEFAULT_BATCH_SIZE);
    }

    /**
     * @return int
     */
    public function timeBudgetSeconds(): int
    {
        return self::positive($this->config['timeBudgetSeconds'] ?? null, self::DEFAULT_TIME_BUDGET_SECONDS);
    }

    /**
     * @param  string $target
     * @param  int    $default
     * @return int
     */
    public function periodDays(string $target, int $default): int
    {
        return self::positive($this->config['periods'][$target] ?? null, $default);
    }

    /**
     * @param  mixed $value
     * @param  int   $default
     * @return int
     */
    private static function positive($value, int $default): int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? $default : $value;
    }
}
