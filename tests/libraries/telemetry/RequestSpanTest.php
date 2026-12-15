<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\RequestSpan;
use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\Libraries\Telemetry\Tracing;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use PHPUnit\Framework\TestCase;

/**
 * A web request's server span continues the caller's trace, is named after the route and records the status.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RequestSpanTest extends TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    const CALLER_SPAN = '00f067aa0ba902b7';

    /**
     * @var InMemoryExporter
     */
    private $exporter;

    /**
     * @var TraceContext
     */
    private $context;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->context = TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-' . self::CALLER_SPAN . '-01');
    }

    private function span(string $method = 'get', float $start = 1700000000.25): RequestSpan
    {
        return new RequestSpan(Tracing::withProcessor(new SimpleSpanProcessor($this->exporter)), $this->context, $method, $start);
    }

    public function testTheServerSpanContinuesTheCallersTraceUnderTheRoute(): void
    {
        $this->span()->end('/api/v1/agent/{id}', 200, 1700000000.5);

        $spans = $this->exporter->getSpans();
        $this->assertCount(1, $spans);
        $span = $spans[0];
        $this->assertSame('GET /api/v1/agent/{id}', $span->getName());
        $this->assertSame(SpanKind::KIND_SERVER, $span->getKind());
        $this->assertSame(self::TRACE_ID, $span->getTraceId());
        $this->assertSame($this->context->spanId(), $span->getSpanId());
        $this->assertSame(self::CALLER_SPAN, $span->getParentSpanId());
        $this->assertSame('GET', $span->getAttributes()->get('http.request.method'));
        $this->assertSame('/api/v1/agent/{id}', $span->getAttributes()->get('http.route'));
        $this->assertSame(200, $span->getAttributes()->get('http.response.status_code'));
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        $this->assertEqualsWithDelta(250000000, $span->getEndEpochNanos() - $span->getStartEpochNanos(), 1000);
    }

    public function testAServerErrorIsAnErrorSpanWithTheErrorClass(): void
    {
        $span = $this->span('post');
        $span->recordError(new \RuntimeException('secret detail'));
        $span->end('/api/v1/issue', 500);

        $data = $this->exporter->getSpans()[0];
        $this->assertSame(StatusCode::STATUS_ERROR, $data->getStatus()->getCode());
        $this->assertSame(\RuntimeException::class, $data->getAttributes()->get('error.type'));
        $this->assertStringNotContainsString('secret detail', json_encode($data->getAttributes()->toArray()));
    }

    public function testAClientErrorIsNotASpanErrorAndAnUnmatchedRouteKeepsTheMethodName(): void
    {
        $this->span()->end(null, 404);

        $data = $this->exporter->getSpans()[0];
        $this->assertSame('GET', $data->getName());
        $this->assertSame(404, $data->getAttributes()->get('http.response.status_code'));
        $this->assertSame(StatusCode::STATUS_UNSET, $data->getStatus()->getCode());
    }

    public function testTheSpanEndsOnce(): void
    {
        $span = $this->span();
        $span->end('/api/v1/agent', 200);
        $span->end('/api/v1/other', 500);

        $this->assertCount(1, $this->exporter->getSpans());
        $this->assertSame('GET /api/v1/agent', $this->exporter->getSpans()[0]->getName());
    }
}
