<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Phalcon\Di\DiInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A Guzzle middleware that records a client span for each outbound call that carries a traceparent: the span has the
 * span id of the traceparent sent, under the current request's or job's span, so the callee's spans hang under it.
 *
 * The calls to Ares (LLM), Hermes (HermesPublisher) and integration hosts (GuardedHttpClient) push it on their
 * handler stack; a call without a traceparent (none is current) records nothing. A failure records its class, not its
 * message: Guzzle's messages hold the full URL, query string included.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ClientSpanMiddleware
{
    /**
     * The name of the middleware on a handler stack.
     */
    const NAME = 'gaia_client_span';

    /**
     * @var string
     */
    private $peer;

    /**
     * @var bool
     */
    private $withPath;

    /**
     * @var DiInterface|null
     */
    private $di;

    /**
     * @param string $peer the called service, e.g. ares, hermes, integration
     * @param bool $withPath whether the URL path names the span (a fixed API path, not one that may hold ids or tokens)
     * @param DiInterface|null $di where the tracer and the current trace are looked up, defaults to the default DI
     */
    public function __construct(string $peer, bool $withPath, ?DiInterface $di = null)
    {
        $this->peer = $peer;
        $this->withPath = $withPath;
        $this->di = $di;
    }

    /**
     * A handler stack on Guzzle's default handler (or the given one) with the middleware pushed.
     *
     * @param string $peer
     * @param bool $withPath
     * @param callable|null $handler a test's mock handler, else Guzzle's default
     * @param DiInterface|null $di
     * @return HandlerStack
     */
    public static function stack(string $peer, bool $withPath, ?callable $handler = null, ?DiInterface $di = null): HandlerStack
    {
        $stack = HandlerStack::create($handler);
        $stack->push(new self($peer, $withPath, $di), self::NAME);

        return $stack;
    }

    /**
     * @param callable $handler the next handler
     * @return callable
     */
    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler) {
            $span = $this->start($request);
            if ($span === null) {
                return $handler($request, $options);
            }
            try {
                $promise = $handler($request, $options);
            } catch (\Throwable $error) {
                $this->fail($span, $error);
                throw $error;
            }

            return $promise->then(
                function ($response) use ($span) {
                    $this->succeed($span, $response);
                    return $response;
                },
                function ($reason) use ($span) {
                    $this->fail($span, $reason);
                    return Create::rejectionFor($reason);
                }
            );
        };
    }

    /**
     * The client span of a request, or null when it carries no traceparent or tracing is off.
     *
     * @param RequestInterface $request
     * @return SpanInterface|null
     */
    private function start(RequestInterface $request): ?SpanInterface
    {
        $tracing = Tracing::current($this->di);
        $sent = $request->getHeaderLine('traceparent');
        if (!$tracing->enabled() || !TraceContext::isValid($sent)) {
            return null;
        }
        $parts = explode('-', $sent);
        $current = CurrentTrace::get($this->di);
        $parent = ($current !== null && $current->traceId() === $parts[1]) ? $current->spanId() : null;
        $method = strtoupper($request->getMethod());
        $uri = $request->getUri();
        $name = $method . ' ' . $this->peer . ($this->withPath ? ' ' . $uri->getPath() : '');

        return $tracing->start($parts[1], $parts[2], $parent, $parts[3], $name, SpanKind::KIND_CLIENT, [
            'http.request.method' => $method,
            'peer.service' => $this->peer,
            'server.address' => $uri->getHost(),
            'server.port' => $uri->getPort(),
            'url.path' => $this->withPath ? $uri->getPath() : null,
        ]);
    }

    /**
     * @param SpanInterface $span
     * @param mixed $response
     * @return void
     */
    private function succeed(SpanInterface $span, $response): void
    {
        if ($response instanceof ResponseInterface) {
            $status = $response->getStatusCode();
            $span->setAttribute('http.response.status_code', $status);
            if ($status >= 400) {
                $span->setStatus(StatusCode::STATUS_ERROR);
            }
        }
        $span->end();
    }

    /**
     * @param SpanInterface $span
     * @param mixed $reason a Throwable, or whatever the promise was rejected with
     * @return void
     */
    private function fail(SpanInterface $span, $reason): void
    {
        if ($reason instanceof \Throwable) {
            if (method_exists($reason, 'getResponse') && $reason->getResponse() instanceof ResponseInterface) {
                $span->setAttribute('http.response.status_code', $reason->getResponse()->getStatusCode());
            }
            $span->setAttribute('error.type', get_class($reason));
            $span->setStatus(StatusCode::STATUS_ERROR, get_class($reason));
        } else {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }
        $span->end();
    }
}
