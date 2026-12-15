<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\Libraries\Telemetry\Tracing;
use Gaia\Libraries\Telemetry\TracingSettings;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * Tracing starts spans with the ids TraceContext chose, and is off without an endpoint.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TracingTest extends TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    const PARENT_ID = '00f067aa0ba902b7';

    public function testASpanCarriesTheContextsIdsUnderItsParent(): void
    {
        $exporter = new InMemoryExporter();
        $tracing = Tracing::withProcessor(new SimpleSpanProcessor($exporter));
        $context = TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01');

        $tracing->startSpan($context, 'GET', SpanKind::KIND_SERVER, ['empty' => '', 'kept' => 'x'])->end();

        $spans = $exporter->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(self::TRACE_ID, $spans[0]->getTraceId());
        $this->assertSame($context->spanId(), $spans[0]->getSpanId());
        $this->assertSame(self::PARENT_ID, $spans[0]->getParentSpanId());
        $this->assertSame(SpanKind::KIND_SERVER, $spans[0]->getKind());
        $this->assertSame('x', $spans[0]->getAttributes()->get('kept'));
        $this->assertFalse($spans[0]->getAttributes()->has('empty'));
    }

    public function testANewTraceIsARootSpanWithTheContextsTraceId(): void
    {
        $exporter = new InMemoryExporter();
        $tracing = Tracing::withProcessor(new SimpleSpanProcessor($exporter));
        $context = TraceContext::start();

        $tracing->startSpan($context, 'job', SpanKind::KIND_CONSUMER)->end();
        $tracing->start(TraceContext::start()->traceId(), 'b7ad6b7169203331', null, '01', 'other', SpanKind::KIND_INTERNAL)->end();

        $spans = $exporter->getSpans();
        $this->assertSame($context->traceId(), $spans[0]->getTraceId());
        $this->assertSame($context->spanId(), $spans[0]->getSpanId());
        $this->assertSame('0000000000000000', $spans[0]->getParentSpanId());
        $this->assertNotSame($context->traceId(), $spans[1]->getTraceId(), 'a pin is used once');
    }

    public function testAnUnsampledParentRecordsNothing(): void
    {
        $exporter = new InMemoryExporter();
        $tracing = Tracing::withProcessor(new SimpleSpanProcessor($exporter));

        $tracing->startSpan(TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-00'), 'GET', SpanKind::KIND_SERVER)->end();

        $this->assertSame([], $exporter->getSpans());
    }

    public function testWithoutAnEndpointTracingIsOff(): void
    {
        $logger = $this->createMock(\Phalcon\Logger\LoggerInterface::class);
        $tracing = Tracing::fromSettings(new TracingSettings(['otlpEndpoint' => '']), 'gaia-web', $logger);
        $context = TraceContext::start();

        $span = $tracing->startSpan($context, 'GET', SpanKind::KIND_SERVER);
        $span->end();
        $tracing->flush();

        $this->assertFalse($tracing->enabled());
        $this->assertFalse($span->isRecording());
        $this->assertSame($context->spanId(), $span->getContext()->getSpanId());
    }

    public function testAnUnreachableEndpointIsLoggedNotThrown(): void
    {
        $logger = $this->createMock(\Phalcon\Logger\LoggerInterface::class);
        $logger->expects($this->atLeastOnce())->method('warning')->with($this->stringContains('trace export failed'));
        $tracing = Tracing::fromSettings(
            new TracingSettings(['otlpEndpoint' => 'http://127.0.0.1:9', 'exportTimeoutMs' => 200]),
            'gaia-web',
            $logger
        );

        $tracing->startSpan(TraceContext::start(), 'GET', SpanKind::KIND_SERVER)->end();
        $tracing->flush();

        $this->assertTrue($tracing->enabled());
    }

    public function testTheRegisteredTracingIsCurrentElseADisabledOne(): void
    {
        $tracing = Tracing::withProcessor(new SimpleSpanProcessor(new InMemoryExporter()));
        $di = new Di();
        $di->setShared(Tracing::SERVICE, $tracing);

        $this->assertSame($tracing, Tracing::current($di));
        $this->assertFalse(Tracing::current(new Di())->enabled());
    }

    public function testTheSettingsNameTheTracesUrl(): void
    {
        $this->assertSame('http://p4m-obs:4318/v1/traces', (new TracingSettings(['otlpEndpoint' => 'http://p4m-obs:4318/']))->tracesUrl());
        $this->assertSame('http://c:4318/v1/traces', (new TracingSettings(['otlpEndpoint' => 'http://c:4318/v1/traces']))->tracesUrl());
        $this->assertFalse((new TracingSettings([]))->enabled());
        $this->assertSame('gaia', (new TracingSettings([]))->serviceName());
    }
}
