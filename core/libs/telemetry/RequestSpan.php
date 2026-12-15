<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;

/**
 * The server span of one web request: it continues the caller's traceparent with the request's own span id, is named
 * after the matched route pattern, and records the status and the error.
 *
 * public/index.php starts it with the request and registers the end; the spans are exported once the response has
 * gone out, and a failed export never fails it. Under FPM the connection is closed before the export; under mod_php
 * the body is flushed but the connection stays open until the export ends (at most the export timeout).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RequestSpan
{
    /**
     * @var Tracing
     */
    private $tracing;

    /**
     * @var SpanInterface
     */
    private $span;

    /**
     * @var string
     */
    private $method;

    /**
     * @var bool whether the span ended, so it ends once
     */
    private $ended = false;

    /**
     * @param Tracing $tracing
     * @param TraceContext $context the request's trace context
     * @param string $method the HTTP method
     * @param float $startTime microtime(true) when the request started
     */
    public function __construct(Tracing $tracing, TraceContext $context, string $method, float $startTime)
    {
        $this->tracing = $tracing;
        $this->method = strtoupper($method);
        $this->span = $tracing->startSpan($context, $this->method, SpanKind::KIND_SERVER, [
            'http.request.method' => $this->method,
        ], $startTime);
    }

    /**
     * End the span when the request ends, whatever answered it, then export once the response is out.
     *
     * @param callable $route gives the matched route pattern, or null
     * @return void
     */
    public function register(callable $route): void
    {
        register_shutdown_function(function () use ($route) {
            $status = http_response_code();
            $status = is_int($status) ? $status : 200;
            // A fatal error ends the script with the status still at its default; it is a server error all the same.
            $fatal = self::fatalError();
            if ($fatal !== null && $status < 500) {
                $status = 500;
            }
            if ($fatal !== null && !$this->ended) {
                $this->span->setAttribute('error.type', $fatal);
            }
            $this->end(self::safeRoute($route), $status);
            if (!$this->tracing->enabled()) {
                return;
            }
            self::finishResponse();
            $this->tracing->flush();
        });
    }

    /**
     * Record the class of the error that answered the request (not its message, which the log redacts and a span
     * would not).
     *
     * @param \Throwable $error
     * @return void
     */
    public function recordError(\Throwable $error): void
    {
        if (!$this->ended) {
            $this->span->setAttribute('error.type', get_class($error));
        }
    }

    /**
     * Name the span after the route, record the status and end it, once.
     *
     * @param string|null $route the matched route pattern, null when none matched
     * @param int $status the HTTP status sent
     * @param float|null $endTime microtime(true) at the end, defaults to now
     * @return void
     */
    public function end(?string $route, int $status, ?float $endTime = null): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        if ($route !== null && $route !== '') {
            $this->span->updateName($this->method . ' ' . $route);
            $this->span->setAttribute('http.route', $route);
        }
        $this->span->setAttribute('http.response.status_code', $status);
        if ($status >= 500) {
            $this->span->setStatus(StatusCode::STATUS_ERROR);
        }
        $this->span->end($endTime === null ? null : (int) round($endTime * 1e9));
    }

    /**
     * Send what is buffered and, under FPM, close the response, so the export that follows does not hold it.
     *
     * @return void
     */
    private static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        while (ob_get_level() > 0 && @ob_end_flush()) {
            // flush every output buffer
        }
        flush();
    }

    /**
     * The error.type of the fatal error that stopped the script, or null when it ran to its end.
     *
     * @return string|null
     */
    private static function fatalError(): ?string
    {
        $error = error_get_last();
        $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
        if (is_array($error) && (($error['type'] ?? 0) & $fatal) !== 0) {
            return 'php.fatal';
        }

        return null;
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
