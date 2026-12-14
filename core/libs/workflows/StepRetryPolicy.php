<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * A step's own retry policy (BPM §4.2, Reliability §3): the optional `retry` entry of a node's config, with
 * `maxAttempts`, `backoffBase` and `backoffMax` (whole numbers, as strings; the backoffs in seconds). Each is capped by
 * the system maximum in config/runtime.php (`retry.limits`), checked at publish. `maxAttempts` 1 means no retry. The
 * step job is queued with the values: maxAttempts as the job's own, the backoffs in its payload's `retry` entry, which
 * the failure policy applies over the kind's settings. The error classes and the retry window stay the runtime's.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StepRetryPolicy
{
    /**
     * The config field and its type in NodeKindCatalog.
     */
    public const FIELD = 'retry';

    /**
     * Setting => [the limit it is capped by in RuntimeConfig::retryLimits(), the name the job's payload `retry` gives
     * it; null for maxAttempts, which is the job's own].
     */
    private const SETTINGS = [
        'maxAttempts' => ['maxAttempts', null],
        'backoffBase' => ['baseSeconds', 'baseSeconds'],
        'backoffMax' => ['maxBackoffSeconds', 'maxBackoffSeconds'],
    ];

    /**
     * The problem with a node's retry value, null when it is valid.
     *
     * @param  string        $name   The config field's name.
     * @param  mixed         $value
     * @param  RuntimeConfig $config
     * @return string|null
     */
    public static function error($name, $value, RuntimeConfig $config)
    {
        if (!is_array($value) || ($value !== [] && array_keys($value) === range(0, count($value) - 1))) {
            return "config.{$name} must be an object with " . implode(', ', array_keys(self::SETTINGS)) . '.';
        }
        $limits = $config->retryLimits();
        $numbers = [];
        foreach ($value as $setting => $number) {
            if (!isset(self::SETTINGS[$setting])) {
                return "config.{$name}.{$setting} is not a retry setting; use " . implode(', ', array_keys(self::SETTINGS)) . '.';
            }
            $whole = self::whole($number);
            if ($whole === null) {
                return "config.{$name}.{$setting} must be a whole number from 1.";
            }
            $limit = $limits[self::SETTINGS[$setting][0]];
            if ($whole > $limit) {
                return "config.{$name}.{$setting} must be at most {$limit}, the system maximum.";
            }
            $numbers[$setting] = $whole;
        }
        if (isset($numbers['backoffBase'], $numbers['backoffMax']) && $numbers['backoffBase'] > $numbers['backoffMax']) {
            return "config.{$name}.backoffBase must not exceed backoffMax.";
        }

        return null;
    }

    /**
     * The job's options and payload entries for a node's config: maxAttempts as the job's own, the backoffs as the
     * payload's `retry`. Empty when the node sets no retry policy or the value is not valid.
     *
     * @param  array $config The node's config.
     * @return array ['maxAttempts' => int|null, 'retry' => array]
     */
    public static function forJob(array $config)
    {
        $policy = ['maxAttempts' => null, 'retry' => []];
        $retry = isset($config[self::FIELD]) && is_array($config[self::FIELD]) ? $config[self::FIELD] : [];
        foreach (self::SETTINGS as $setting => list(, $jobName)) {
            $whole = isset($retry[$setting]) ? self::whole($retry[$setting]) : null;
            if ($whole === null) {
                continue;
            }
            if ($jobName === null) {
                $policy['maxAttempts'] = $whole;
            } else {
                $policy['retry'][$jobName] = $whole;
            }
        }

        return $policy;
    }

    /**
     * @param  mixed $value
     * @return int|null
     */
    private static function whole($value)
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value) && strlen($value) < 10)) {
            return null;
        }

        return (int) $value >= 1 ? (int) $value : null;
    }
}
