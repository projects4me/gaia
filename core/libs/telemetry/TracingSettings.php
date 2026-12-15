<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

/**
 * The tracing settings of config/telemetry.php: where spans go and what they are labelled with.
 *
 * Read from the file itself, like the logging settings, because the tracer is set up at the top of
 * public/index.php and cli.php, before the configuration is loaded into the DI.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TracingSettings
{
    /**
     * The path of the OTLP/HTTP trace endpoint under the collector's base URL.
     */
    const TRACES_PATH = '/v1/traces';

    /**
     * @var string
     */
    private $endpoint;

    /**
     * @var string
     */
    private $serviceName;

    /**
     * @var string
     */
    private $environment;

    /**
     * @var int
     */
    private $exportTimeoutMs;

    /**
     * @param array $settings otlpEndpoint, serviceName, environment, exportTimeoutMs
     */
    public function __construct(array $settings)
    {
        $this->endpoint = trim((string) ($settings['otlpEndpoint'] ?? ''));
        $this->serviceName = trim((string) ($settings['serviceName'] ?? '')) ?: 'gaia';
        $this->environment = trim((string) ($settings['environment'] ?? '')) ?: 'local';
        $this->exportTimeoutMs = max(100, (int) ($settings['exportTimeoutMs'] ?? 1000));
    }

    /**
     * The settings of a config file; none (tracing off) when the file is missing.
     *
     * @param string $file e.g. APP_PATH . '/config/telemetry.php'
     * @return TracingSettings
     */
    public static function fromFile(string $file): TracingSettings
    {
        if (!is_file($file)) {
            return new self([]);
        }
        $config = (static function (string $path) {
            $config = [];
            return include $path;
        })($file);

        return new self(is_array($config['telemetry'] ?? null) ? $config['telemetry'] : []);
    }

    /**
     * Whether spans are exported: only when an endpoint is set.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->endpoint !== '';
    }

    /**
     * The URL spans are posted to: the base endpoint with /v1/traces, unless it already ends with it.
     *
     * @return string
     */
    public function tracesUrl(): string
    {
        $base = rtrim($this->endpoint, '/');
        if (substr($base, -strlen(self::TRACES_PATH)) === self::TRACES_PATH) {
            return $base;
        }

        return $base . self::TRACES_PATH;
    }

    /**
     * @return string
     */
    public function serviceName(): string
    {
        return $this->serviceName;
    }

    /**
     * @return string
     */
    public function environment(): string
    {
        return $this->environment;
    }

    /**
     * @return int
     */
    public function exportTimeoutMs(): int
    {
        return $this->exportTimeoutMs;
    }
}
