<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use OpenTelemetry\SDK\Trace\IdGeneratorInterface;
use OpenTelemetry\SDK\Trace\RandomIdGenerator;

/**
 * Gives the SDK the ids Gaia already chose for a span.
 *
 * TraceContext picks the request's span id when the request starts and a new span id for every outbound
 * traceparent, and those ids are already in logs, outbox rows, jobs and the headers Ares and Hermes received. The
 * span recorded for each must carry the same ids, so Tracing pins them here just before it starts the span; anything
 * started without a pin gets random ids.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class PinnedIdGenerator implements IdGeneratorInterface
{
    /**
     * @var string|null
     */
    private $traceId;

    /**
     * @var string|null
     */
    private $spanId;

    /**
     * @var RandomIdGenerator
     */
    private $random;

    public function __construct()
    {
        $this->random = new RandomIdGenerator();
    }

    /**
     * The ids the next span gets.
     *
     * @param string $traceId 32 hex characters; used only when the span has no parent
     * @param string $spanId 16 hex characters
     * @return void
     */
    public function pin(string $traceId, string $spanId): void
    {
        $this->traceId = $traceId;
        $this->spanId = $spanId;
    }

    /**
     * Forget a pin the SDK did not use, so the next span is not given it.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->traceId = null;
        $this->spanId = null;
    }

    /**
     * {@inheritdoc}
     */
    public function generateTraceId(): string
    {
        $traceId = $this->traceId ?? $this->random->generateTraceId();
        $this->traceId = null;

        return $traceId;
    }

    /**
     * {@inheritdoc}
     */
    public function generateSpanId(): string
    {
        $spanId = $this->spanId ?? $this->random->generateSpanId();
        $this->spanId = null;

        return $spanId;
    }
}
