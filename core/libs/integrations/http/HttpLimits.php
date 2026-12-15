<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

/**
 * The limits of one outbound call: timeouts, the response size cap and the response header caps.
 *
 * The installation sets the defaults and the ceilings (config/integrations.php); a connector may change the timeouts
 * and the size cap through its limits(), but never above the ceilings. A value that is not a positive number falls
 * back to its default. Immutable.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class HttpLimits
{
    public const DEFAULT_CONNECT_TIMEOUT_SECONDS = 3.0;
    public const DEFAULT_TIMEOUT_SECONDS = 15.0;
    public const DEFAULT_MAX_TIMEOUT_SECONDS = 60.0;
    public const DEFAULT_MAX_RESPONSE_BYTES = 5242880;
    public const DEFAULT_MAX_RESPONSE_BYTES_CEILING = 20971520;
    public const DEFAULT_MAX_HEADERS = 100;
    public const DEFAULT_MAX_HEADER_BYTES = 65536;

    /**
     * The limits a connector's limits() may set.
     */
    public const CONNECTOR_KEYS = ['connectTimeoutSeconds', 'timeoutSeconds', 'maxResponseBytes'];

    /**
     * @var float
     */
    private $connectTimeoutSeconds;

    /**
     * @var float
     */
    private $timeoutSeconds;

    /**
     * @var float
     */
    private $maxTimeoutSeconds;

    /**
     * @var int
     */
    private $maxResponseBytes;

    /**
     * @var int
     */
    private $maxResponseBytesCeiling;

    /**
     * @var int
     */
    private $maxHeaders;

    /**
     * @var int
     */
    private $maxHeaderBytes;

    /**
     * @param array $settings the `integrations.http` settings; missing or invalid values take their defaults
     */
    public function __construct(array $settings = [])
    {
        $this->maxTimeoutSeconds = self::positiveFloat($settings['maxTimeoutSeconds'] ?? null, self::DEFAULT_MAX_TIMEOUT_SECONDS);
        $this->connectTimeoutSeconds = min(
            self::positiveFloat($settings['connectTimeoutSeconds'] ?? null, self::DEFAULT_CONNECT_TIMEOUT_SECONDS),
            $this->maxTimeoutSeconds
        );
        $this->timeoutSeconds = min(
            self::positiveFloat($settings['timeoutSeconds'] ?? null, self::DEFAULT_TIMEOUT_SECONDS),
            $this->maxTimeoutSeconds
        );
        $this->maxResponseBytesCeiling = self::positiveInt(
            $settings['maxResponseBytesCeiling'] ?? null,
            self::DEFAULT_MAX_RESPONSE_BYTES_CEILING
        );
        $this->maxResponseBytes = min(
            self::positiveInt($settings['maxResponseBytes'] ?? null, self::DEFAULT_MAX_RESPONSE_BYTES),
            $this->maxResponseBytesCeiling
        );
        $this->maxHeaders = self::positiveInt($settings['maxHeaders'] ?? null, self::DEFAULT_MAX_HEADERS);
        $this->maxHeaderBytes = self::positiveInt($settings['maxHeaderBytes'] ?? null, self::DEFAULT_MAX_HEADER_BYTES);
    }

    /**
     * These limits changed by a connector's limits(): each of CONNECTOR_KEYS it sets replaces the installation's
     * value, capped at the installation's ceiling. Other keys and invalid values are ignored.
     *
     * @param  array $overrides e.g. ['timeoutSeconds' => 30]
     * @return HttpLimits
     */
    public function withConnectorLimits(array $overrides): HttpLimits
    {
        $limits = clone $this;
        if (isset($overrides['connectTimeoutSeconds'])) {
            $limits->connectTimeoutSeconds = min(
                self::positiveFloat($overrides['connectTimeoutSeconds'], $this->connectTimeoutSeconds),
                $this->maxTimeoutSeconds
            );
        }
        if (isset($overrides['timeoutSeconds'])) {
            $limits->timeoutSeconds = min(
                self::positiveFloat($overrides['timeoutSeconds'], $this->timeoutSeconds),
                $this->maxTimeoutSeconds
            );
        }
        if (isset($overrides['maxResponseBytes'])) {
            $limits->maxResponseBytes = min(
                self::positiveInt($overrides['maxResponseBytes'], $this->maxResponseBytes),
                $this->maxResponseBytesCeiling
            );
        }

        return $limits;
    }

    /**
     * @return float
     */
    public function connectTimeoutSeconds(): float
    {
        return $this->connectTimeoutSeconds;
    }

    /**
     * @return float
     */
    public function timeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    /**
     * @return int
     */
    public function maxResponseBytes(): int
    {
        return $this->maxResponseBytes;
    }

    /**
     * @return int
     */
    public function maxHeaders(): int
    {
        return $this->maxHeaders;
    }

    /**
     * @return int
     */
    public function maxHeaderBytes(): int
    {
        return $this->maxHeaderBytes;
    }

    /**
     * @param  mixed $value
     * @param  float $default
     * @return float
     */
    private static function positiveFloat($value, float $default): float
    {
        $number = filter_var($value, FILTER_VALIDATE_FLOAT);

        return $number === false || $number <= 0 ? $default : (float) $number;
    }

    /**
     * @param  mixed $value
     * @param  int   $default
     * @return int
     */
    private static function positiveInt($value, int $default): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $number === false ? $default : $number;
    }
}
