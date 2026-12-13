<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Exception;
use Gaia\Exception\ErrorResponse;
use Gaia\Libraries\Telemetry\CurrentTrace;
use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\MVC\REST\Controllers\Components\Events\Support\HermesPublisher;
use Gaia\Services\LLM;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Phalcon\Di\Di;
use Phalcon\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * The current trace reaches the places that carry it: the outbound calls to
 * Ares and Hermes (a child traceparent) and the JSON error body (the
 * correlation id).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OutboundTraceparentTest extends TestCase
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
     * @var array
     */
    private $history = [];

    protected function setUp(): void
    {
        $this->previous = Di::getDefault();
        $this->context = TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-00f067aa0ba902b7-01');
        $di = new Di();
        $di->setShared(CurrentTrace::SERVICE, $this->context);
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

    private function client(int $status): Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler([new GuzzleResponse($status, [], '{}')]));
        $stack->push(Middleware::history($this->history));
        return new Client(['handler' => $stack]);
    }

    private function assertSentTraceparent(): void
    {
        $this->assertCount(1, $this->history);
        $traceparent = $this->history[0]['request']->getHeaderLine('traceparent');
        $this->assertTrue(TraceContext::isValid($traceparent), $traceparent);
        $this->assertSame(self::TRACE_ID, TraceContext::fromTraceparent($traceparent)->traceId());
    }

    public function testCurrentTraceReadsTheRegisteredContext(): void
    {
        $this->assertSame($this->context, CurrentTrace::get());
        $this->assertSame(self::TRACE_ID, CurrentTrace::correlationId());
        $this->assertSame(['traceparent'], array_keys(CurrentTrace::outboundHeaders()));
    }

    public function testWithoutAContextNothingIsAdded(): void
    {
        $empty = new Di();

        $this->assertNull(CurrentTrace::get($empty));
        $this->assertNull(CurrentTrace::correlationId($empty));
        $this->assertSame([], CurrentTrace::outboundHeaders($empty));
    }

    public function testAresDocAssistCarriesTheTrace(): void
    {
        (new LLM($this->client(202)))->requestDocAssist(['requestId' => 'da-1']);

        $this->assertSentTraceparent();
        $this->assertSame('application/json', $this->history[0]['request']->getHeaderLine('Content-Type'));
    }

    public function testAresPlanIssueCarriesTheTrace(): void
    {
        (new LLM($this->client(200)))->generateIssuePlan(['issueSubject' => 's']);

        $this->assertSentTraceparent();
    }

    public function testAresConnectionTestCarriesTheTrace(): void
    {
        (new LLM($this->client(200)))->testConnection();

        $this->assertSentTraceparent();
    }

    public function testHermesPublishCarriesTheTrace(): void
    {
        $publisher = new class ($this->client(200)) extends HermesPublisher {
            public function post(array $envelope): bool
            {
                return $this->postEnvelope($envelope);
            }
        };

        $this->assertTrue($publisher->post(['event' => 'issue.updated']));
        $this->assertSentTraceparent();
        $this->assertNotSame('', $this->history[0]['request']->getHeaderLine('X-Hermes-Secret'));
    }

    public function testASentErrorCarriesTheCorrelationId(): void
    {
        $shared = $this->getMockBuilder(Response::class)->onlyMethods(['send'])->getMock();
        $shared->expects($this->once())->method('send')->willReturnSelf();
        Di::getDefault()->setShared('response', $shared);

        $returned = (new Exception\ResourceNotFound('gone'))->handle();

        $this->assertSame(
            ['error' => 'gone', 'correlationId' => self::TRACE_ID],
            json_decode($returned->getContent(), true)
        );
    }

    public function testAPhalconErrorCarriesTheCorrelationId(): void
    {
        $response = $this->getMockBuilder(Response::class)->onlyMethods(['send'])->getMock();
        $response->method('send')->willReturnSelf();

        (new Exception\PhalconError(new \RuntimeException('boom')))->handle($response);

        $body = json_decode($response->getContent(), true);
        $this->assertSame('internalServerError', $body['error']);
        $this->assertSame(self::TRACE_ID, $body['correlationId']);
    }

    public function testOnlyAJsonObjectBodyGetsTheId(): void
    {
        $empty = new Response();
        $this->assertSame('', (string) ErrorResponse::withCorrelationId($empty, self::TRACE_ID)->getContent());

        $list = (new Response())->setJsonContent(['a', 'b']);
        $this->assertSame(['a', 'b'], json_decode(ErrorResponse::withCorrelationId($list, self::TRACE_ID)->getContent(), true));

        $nested = (new Response())->setContent('{"errors":[],"meta":{}}');
        $this->assertSame(
            '{"errors":[],"meta":{},"correlationId":"' . self::TRACE_ID . '"}',
            ErrorResponse::withCorrelationId($nested, self::TRACE_ID)->getContent()
        );

        $object = (new Response())->setJsonContent(['error' => 'x']);
        $this->assertSame(['error' => 'x'], json_decode(ErrorResponse::withCorrelationId($object, null)->getContent(), true));
    }
}
