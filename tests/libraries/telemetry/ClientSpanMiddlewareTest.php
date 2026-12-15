<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\ClientSpanMiddleware;
use Gaia\Libraries\Telemetry\CurrentTrace;
use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\Libraries\Telemetry\Tracing;
use Gaia\MVC\REST\Controllers\Components\Events\Support\HermesPublisher;
use Gaia\Services\LLM;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * Outbound calls (Ares, Hermes) record a client span whose context is the traceparent they sent, under the current
 * request's span.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ClientSpanMiddlewareTest extends TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    /**
     * @var Di|null
     */
    private $previous;

    /**
     * @var TraceContext
     */
    private $context;

    /**
     * @var InMemoryExporter
     */
    private $exporter;

    /**
     * @var array
     */
    private $history = [];

    protected function setUp(): void
    {
        $this->previous = Di::getDefault();
        $this->exporter = new InMemoryExporter();
        $this->context = TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-00f067aa0ba902b7-01');
        $di = new Di();
        $di->setShared(CurrentTrace::SERVICE, $this->context);
        $di->setShared(Tracing::SERVICE, Tracing::withProcessor(new SimpleSpanProcessor($this->exporter)));
        Di::setDefault($di);
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            Di::setDefault($this->previous);
        } else {
            Di::reset();
        }
    }

    /**
     * A client whose stack has the middleware, as LLM and HermesPublisher build theirs.
     *
     * @param string $peer
     * @param array $queue responses or exceptions
     * @return Client
     */
    private function client(string $peer, array $queue): Client
    {
        $this->history = [];
        $stack = ClientSpanMiddleware::stack($peer, true, new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    private function sentSpanId(): string
    {
        return explode('-', $this->history[0]['request']->getHeaderLine('traceparent'))[2];
    }

    public function testAnAresCallIsAClientSpanWithTheSentTraceparent(): void
    {
        (new LLM($this->client('ares', [new Response(202, [], '{}')])))->requestDocAssist(['requestId' => 'da-1']);

        $span = $this->exporter->getSpans()[0];
        $this->assertSame('POST ares /clio/requests', $span->getName());
        $this->assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        $this->assertSame(self::TRACE_ID, $span->getTraceId());
        $this->assertSame($this->sentSpanId(), $span->getSpanId());
        $this->assertSame($this->context->spanId(), $span->getParentSpanId());
        $this->assertSame('ares', $span->getAttributes()->get('peer.service'));
        $this->assertSame(202, $span->getAttributes()->get('http.response.status_code'));
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function testAHermesPublishIsAClientSpan(): void
    {
        $publisher = new HermesPublisher($this->client('hermes', [new Response(200)]));
        $method = new \ReflectionMethod($publisher, 'postEnvelope');

        $this->assertTrue($method->invoke($publisher, ['event' => 'issue.updated']));

        $span = $this->exporter->getSpans()[0];
        $this->assertSame($this->sentSpanId(), $span->getSpanId());
        $this->assertSame('hermes', $span->getAttributes()->get('peer.service'));
    }

    public function testAFailedCallIsAnErrorSpanWithTheErrorClassOnly(): void
    {
        $client = $this->client('ares', [new ConnectException('cannot reach http://ares:8000/?key=secret', new Request('GET', '/'))]);

        try {
            $client->get('http://ares:8000/', ['headers' => CurrentTrace::outboundHeaders()]);
            $this->fail('the failure reaches the caller');
        } catch (ConnectException $expected) {
            // the caller still sees it
        }

        $span = $this->exporter->getSpans()[0];
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame(ConnectException::class, $span->getAttributes()->get('error.type'));
        $this->assertStringNotContainsString('secret', json_encode($span->getAttributes()->toArray()) . $span->getStatus()->getDescription());
        $this->assertSame([], $span->getEvents());
    }

    public function testAServerErrorAnswerIsAnErrorSpan(): void
    {
        $client = $this->client('ares', [new Response(503)]);

        $client->get('http://ares:8000/', ['headers' => CurrentTrace::outboundHeaders(), 'http_errors' => false]);

        $span = $this->exporter->getSpans()[0];
        $this->assertSame(503, $span->getAttributes()->get('http.response.status_code'));
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
    }

    public function testACallWithoutATraceparentRecordsNothing(): void
    {
        $this->client('ares', [new Response(200)])->get('http://ares:8000/');

        $this->assertSame([], $this->exporter->getSpans());
    }
}
