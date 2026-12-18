<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;

/**
 * The limits of one outbound call: timeouts, the response size cap and the response header caps.
 *
 * The timeouts and the response cap are limits of the catalog (Limits D-003): the installation sets the default and
 * the maximum (config/limits.php, Settings); a connector may change them through its limits() and a connection through
 * its own override, but never above the maximum. Immutable.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class HttpLimits
{
    public const DEFAULT_MAX_HEADERS = 100;
    public const DEFAULT_MAX_HEADER_BYTES = 65536;

    /**
     * The limits a connector's limits() may set.
     */
    public const CONNECTOR_KEYS = ['connectTimeoutSeconds', 'timeoutSeconds', 'maxResponseBytes'];

    /**
     * The catalog key behind each limit the catalog holds (Limits D-003). The response cap is external.responseBytes
     * (5 MB, maximum 20 MB).
     */
    private const KEYS = [
        'connectTimeoutSeconds' => 'external.connectTimeoutSeconds',
        'timeoutSeconds' => 'external.totalTimeoutSeconds',
        'maxResponseBytes' => 'external.responseBytes',
    ];

    /**
     * @var LimitResolver
     */
    private $resolver;

    /**
     * @var float
     */
    private $connectTimeoutSeconds;

    /**
     * @var float
     */
    private $timeoutSeconds;

    /**
     * @var int
     */
    private $maxResponseBytes;

    /**
     * @var int
     */
    private $maxHeaders;

    /**
     * @var int
     */
    private $maxHeaderBytes;

    /**
     * The timeouts and the response cap are the catalog's limits (the Settings value over the environment's default,
     * capped by the maximum); the header caps are the `integrations.http` settings, defaulted when missing or invalid.
     *
     * @param array $settings the `integrations.http` settings: maxHeaders, maxHeaderBytes
     * @param LimitResolver|null $resolver defaults to the configured resolver
     */
    public function __construct(array $settings = [], ?LimitResolver $resolver = null)
    {
        $this->resolver = $resolver ?? LimitResolver::fromConfig();
        $this->maxHeaders = self::positiveInt($settings['maxHeaders'] ?? null, self::DEFAULT_MAX_HEADERS);
        $this->maxHeaderBytes = self::positiveInt($settings['maxHeaderBytes'] ?? null, self::DEFAULT_MAX_HEADER_BYTES);
        $this->resolve(LimitScope::system());
    }

    /**
     * These limits for one call: the connector's limits() (each of CONNECTOR_KEYS it sets, a valid number) and, when
     * given, the connection's own override, each capped at the catalog's maximum. Other keys are ignored.
     *
     * @param  array $overrides e.g. ['timeoutSeconds' => 30]
     * @param  LimitScope|null $scope the connection's scope (LimitScope::forConnection); its connector layer is replaced
     *                         by $overrides
     * @return HttpLimits
     */
    public function withConnectorLimits(array $overrides, ?LimitScope $scope = null): HttpLimits
    {
        $values = [];
        foreach (self::KEYS as $name => $key) {
            if (isset($overrides[$name])) {
                $values[$key] = $overrides[$name];
            }
        }
        $limits = clone $this;
        $limits->resolve(($scope ?? LimitScope::system())->withConnector($values));

        return $limits;
    }

    /**
     * @param LimitScope $scope
     * @return void
     */
    private function resolve(LimitScope $scope): void
    {
        $this->connectTimeoutSeconds = (float) $this->resolver->effective(self::KEYS['connectTimeoutSeconds'], $scope);
        $this->timeoutSeconds = (float) $this->resolver->effective(self::KEYS['timeoutSeconds'], $scope);
        $this->maxResponseBytes = (int) $this->resolver->effective(self::KEYS['maxResponseBytes'], $scope);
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
     * @param  int   $default
     * @return int
     */
    private static function positiveInt($value, int $default): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $number === false ? $default : $number;
    }
}
