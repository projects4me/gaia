<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use Phalcon\Logger\LoggerInterface;

/**
 * Writes one info entry per HTTP request when the response has been sent:
 * event http.request with the method, the matched route pattern (never the raw
 * URI with ids), the status and the duration. Request metrics are built from it.
 *
 * public/index.php registers it at boot, like the ServerTimingRecorder.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RequestLogRecorder
{
    const EVENT = 'http.request';

    /**
     * The route of a request that matched none (a 404, or a failure before routing).
     */
    const UNMATCHED = 'unmatched';

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var float microtime(true) at the start of the request
     */
    private $requestStart;

    /**
     * @var bool whether the line was written, so it is written once
     */
    private $recorded = false;

    /**
     * @param LoggerInterface $logger
     * @param float $requestStart microtime(true) at the start of the request
     */
    public function __construct(LoggerInterface $logger, float $requestStart)
    {
        $this->logger = $logger;
        $this->requestStart = $requestStart;
    }

    /**
     * Writes the line when the request ends, whatever answered it (errors included).
     *
     * @param string $method the HTTP method
     * @param callable $route gives the matched route pattern, or null
     */
    public function register(string $method, callable $route)
    {
        register_shutdown_function(function () use ($method, $route) {
            $status = http_response_code();
            $this->record($method, self::safeRoute($route), is_int($status) ? $status : 200);
        });
    }

    /**
     * Writes the request line, once.
     *
     * @param string $method
     * @param string|null $route the matched route pattern, null when none matched
     * @param int $status
     * @param float|null $now microtime(true) at the end, defaults to now
     */
    public function record(string $method, ?string $route, int $status, ?float $now = null)
    {
        if ($this->recorded) {
            return;
        }
        $this->recorded = true;
        $this->logger->info(self::EVENT, $this->line($method, $route, $status, $now ?? microtime(true)));
    }

    /**
     * The fields of the request line.
     *
     * @param string $method
     * @param string|null $route
     * @param int $status
     * @param float $now
     * @return array
     */
    public function line(string $method, ?string $route, int $status, float $now): array
    {
        return [
            'event' => self::EVENT,
            'method' => strtoupper($method),
            'route' => ($route === null || $route === '') ? self::UNMATCHED : $route,
            'status' => $status,
            'duration_ms' => round(max(0.0, $now - $this->requestStart) * 1000, 1),
        ];
    }

    /**
     * The route from the resolver; a failing resolver counts as no match.
     *
     * @param callable $route
     * @return string|null
     */
    private static function safeRoute(callable $route): ?string
    {
        try {
            $pattern = $route();
            return is_string($pattern) ? $pattern : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
