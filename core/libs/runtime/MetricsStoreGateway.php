<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * The metrics store, seen from Gaia: it owns the store's URL and the HTTP transport, and reads the recorded web p95
 * (the Loki recording rule p4m_http_server_request_duration_ms:p95_5m, observability/rules/gaia-web.yaml) with an
 * instant query (Reliability §4.3). It fails open: when the store is off (no URL), down, slow or answers something
 * it cannot read, it returns no value and logs a "backpressure signal unavailable" line, never an exception.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MetricsStoreGateway
{
    /**
     * The slowest web route's p95 over the last 5 minutes, in milliseconds.
     */
    public const WEB_P95_QUERY = 'max(p4m_http_server_request_duration_ms:p95_5m)';

    public const TIMEOUT_SECONDS = 2.0;

    /**
     * @var string The store's base URL, without a trailing slash; empty when off
     */
    private $baseUrl;

    /**
     * @var ClientInterface|null
     */
    private $httpClient;

    /**
     * @var bool Whether the "off" line was already logged
     */
    private $offLogged = false;

    /**
     * @param string $baseUrl The store's base URL; empty turns the signal off
     * @param ClientInterface|null $httpClient A test client, else a Guzzle client with a 2 s timeout
     */
    public function __construct(string $baseUrl, ?ClientInterface $httpClient = null)
    {
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $this->httpClient = $httpClient;
    }

    /**
     * A gateway to the store the runtime configuration names (RUNTIME_METRICS_STORE_URL).
     *
     * @param RuntimeConfig $config
     * @return self
     */
    public static function fromConfig(RuntimeConfig $config): self
    {
        return new self($config->metricsStoreUrl());
    }

    /**
     * The slowest web route's p95 in milliseconds, or null when the store is off, fails, or has no sample (no
     * request in the window).
     *
     * @return float|null
     */
    public function webP95Ms(): ?float
    {
        return $this->instant(self::WEB_P95_QUERY, 'web p95');
    }

    /**
     * Runs an instant query that yields at most one sample and returns its value.
     *
     * @param string $query
     * @param string $signal The signal's name, for the log line
     * @return float|null
     */
    private function instant(string $query, string $signal): ?float
    {
        if ($this->baseUrl === '') {
            if (!$this->offLogged) {
                $this->offLogged = true;
                $this->log('info', $signal . ': the metrics store is off (RUNTIME_METRICS_STORE_URL is empty)');
            }

            return null;
        }

        try {
            $response = $this->client()->request('GET', $this->baseUrl . '/api/v1/query', [
                'query' => ['query' => $query],
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
            ]);
            $body = json_decode((string) $response->getBody(), true);
        } catch (\Throwable $e) {
            $this->log('warning', $signal . ': ' . $e->getMessage());

            return null;
        }

        if (!is_array($body) || ($body['status'] ?? null) !== 'success' || !is_array($body['data']['result'] ?? null)) {
            $this->log('warning', $signal . ': the metrics store answered an unreadable result');

            return null;
        }

        $sample = $body['data']['result'][0]['value'][1] ?? null;
        if (!is_numeric($sample)) {
            // No sample: no web request in the window, so no latency to slow down for.
            return null;
        }
        $value = (float) $sample;

        return is_finite($value) ? $value : null;
    }

    /**
     * @return ClientInterface
     */
    private function client(): ClientInterface
    {
        if ($this->httpClient === null) {
            $this->httpClient = new Client([
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => true,
            ]);
        }

        return $this->httpClient;
    }

    /**
     * @param string $level
     * @param string $detail
     * @return void
     */
    private function log(string $level, string $detail): void
    {
        global $logger;
        if ($logger) {
            $logger->{$level}('backpressure signal unavailable: ' . $detail);
        }
    }
}
