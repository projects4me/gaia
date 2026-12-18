<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Http\BlockedDestinationError;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\Libraries\Integrations\Http\HttpNetworkError;
use Gaia\Libraries\Integrations\Http\HttpTimeoutError;
use Gaia\Libraries\Integrations\Http\ResponseLimitError;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Telemetry\CurrentTrace;
use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\Libraries\Telemetry\Tracing;
use Gaia\Libraries\Workflows\ErrorPorts;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * The guarded outbound client: blocked destinations (by name and by address), the pinned connection, the allowlist
 * mode, the size and header caps, the timeout classification and the trace and idempotency headers.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GuardedHttpClientTest extends TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    public function testRefusesANameThatResolvesToLoopback()
    {
        $client = $this->client([new Response(200)], ['sneaky.example' => ['127.0.0.1']]);

        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'https://sneaky.example/hook');
        });
    }

    public function testRefusesANameThatResolvesToTheMetadataAddress()
    {
        $client = $this->client([new Response(200)], ['metadata.example' => ['169.254.169.254']]);

        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'http://metadata.example/latest/meta-data/');
        });
    }

    public function testRefusesBlockedAddressLiterals()
    {
        foreach (['http://169.254.169.254/latest/meta-data/', 'http://127.0.0.1:8080/', 'http://[::1]/', 'http://[::ffff:10.0.0.1]/',
            'http://2130706433/', 'http://0x7f.1/', 'http://0177.0.0.1/', 'http://127.1/', 'http://127.0.0.1./'] as $url) {
            $client = $this->client([new Response(200)]);
            $this->expectBlocked(function () use ($client, $url) {
                $client->send('GET', $url);
            });
        }
    }

    public function testRefusesAHostWhenAnyOfItsAddressesIsBlocked()
    {
        $client = $this->client([new Response(200)], ['mixed.example' => ['140.82.112.3', '10.0.0.5']]);

        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'https://mixed.example/');
        });
    }

    public function testRefusesSchemesOtherThanHttp()
    {
        $client = $this->client([new Response(200)]);

        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'file:///etc/passwd');
        });
        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'gopher://api.example/');
        });
    }

    public function testAHostThatDoesNotResolveIsARetryableNetworkError()
    {
        $client = $this->client([new Response(200)], []);

        try {
            $client->send('GET', 'https://nowhere.example/');
            $this->fail('An unresolved host must fail.');
        } catch (HttpNetworkError $e) {
            $this->assertSame(JobError::RETRYABLE, $e->errorClass());
        }
    }

    public function testPinsTheConnectionToTheCheckedAddressWithoutRedirectsOrProxy()
    {
        $client = $this->client([new Response(200, [], 'ok')], ['api.example' => ['140.82.112.3']]);

        $response = $client->send('GET', 'https://api.example/repos');

        $this->assertSame(200, $response->getStatusCode());
        $options = $this->history[0]['options'];
        $this->assertSame(['api.example:443:140.82.112.3'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        $this->assertFalse($options['http_errors']);
    }

    public function testPinsIpv6AddressesInBrackets()
    {
        $client = $this->client([new Response(200)], ['v6.example' => ['2606:4700:4700::1111']]);

        $client->send('GET', 'http://v6.example:8080/');

        $this->assertSame(['v6.example:8080:[2606:4700:4700::1111]'], $this->history[0]['options']['curl'][CURLOPT_RESOLVE]);
    }

    public function testPinsEveryCheckedAddress()
    {
        $client = $this->client([new Response(200)], ['dual.example' => ['140.82.112.3', '2606:4700:4700::1111']]);

        $client->send('GET', 'https://dual.example/');

        $this->assertSame(['dual.example:443:140.82.112.3,[2606:4700:4700::1111]'], $this->history[0]['options']['curl'][CURLOPT_RESOLVE]);
    }

    public function testReturnsErrorStatusesToTheConnector()
    {
        $client = $this->client([new Response(503)], ['api.example' => ['140.82.112.3']]);

        $this->assertSame(503, $client->send('GET', 'https://api.example/')->getStatusCode());
    }

    public function testAllowlistModeRefusesUnlistedHosts()
    {
        $resolver = ['api.github.com' => ['140.82.112.3'], 'other.example' => ['140.82.112.4']];
        $client = $this->client([new Response(200), new Response(200)], $resolver, new DestinationPolicy(['api.github.com']));

        $this->assertSame(200, $client->send('GET', 'https://api.github.com/')->getStatusCode());
        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'https://other.example/');
        });
    }

    public function testAllowlistModeStillRefusesBlockedAddresses()
    {
        $client = $this->client([new Response(200)], ['internal.example' => ['192.168.1.20']], new DestinationPolicy(['internal.example']));

        $this->expectBlocked(function () use ($client) {
            $client->send('GET', 'https://internal.example/');
        });
    }

    public function testRefusesABodyLargerThanTheCap()
    {
        $client = $this->client([new Response(200, [], str_repeat('x', 101))], ['api.example' => ['140.82.112.3']], null, [], null, ['external.responseBytes' => ['default' => 100, 'maximum' => null]]);

        $this->expectException(ResponseLimitError::class);
        $client->send('GET', 'https://api.example/');
    }

    public function testRefusesAnAnnouncedBodyLargerThanTheCap()
    {
        $client = $this->client([new Response(200, ['Content-Length' => '5000'], 'x')], ['api.example' => ['140.82.112.3']], null, [], null, ['external.responseBytes' => ['default' => 100, 'maximum' => null]]);

        $this->expectException(ResponseLimitError::class);
        $client->send('GET', 'https://api.example/');
    }

    public function testAcceptsABodyAtTheCap()
    {
        $client = $this->client([new Response(200, [], str_repeat('x', 100))], ['api.example' => ['140.82.112.3']], null, [], null, ['external.responseBytes' => ['default' => 100, 'maximum' => null]]);

        $this->assertSame(100, strlen((string) $client->send('GET', 'https://api.example/')->getBody()));
    }

    public function testResponseLimitErrorsAreNotRetried()
    {
        $this->assertSame(JobError::NON_RETRYABLE, (new ResponseLimitError('too big'))->errorClass());
    }

    public function testRefusesTooManyHeaders()
    {
        $headers = [];
        for ($i = 0; $i < 4; $i++) {
            $headers['X-H' . $i] = 'v';
        }
        $client = $this->client([new Response(200, $headers)], ['api.example' => ['140.82.112.3']], null, ['maxHeaders' => 3]);

        $this->expectException(ResponseLimitError::class);
        $client->send('GET', 'https://api.example/');
    }

    public function testRefusesHeadersLargerThanTheCap()
    {
        $client = $this->client([new Response(200, ['X-Big' => str_repeat('a', 200)])], ['api.example' => ['140.82.112.3']], null, ['maxHeaderBytes' => 100]);

        $this->expectException(ResponseLimitError::class);
        $client->send('GET', 'https://api.example/');
    }

    public function testATimeoutIsRetryableAndRoutesToTheTimeoutPort()
    {
        $timeout = new ConnectException(
            'cURL error 28: Operation timed out after 15001 milliseconds',
            new Request('GET', 'https://api.example/'),
            null,
            ['errno' => 28]
        );
        $client = $this->client([$timeout], ['api.example' => ['140.82.112.3']]);

        try {
            $client->send('GET', 'https://api.example/');
            $this->fail('A timeout must fail.');
        } catch (HttpTimeoutError $e) {
            $this->assertSame(JobError::RETRYABLE, $e->errorClass());
            $this->assertSame(ErrorPorts::TIMEOUT, ErrorPorts::classOf($e));
        }
    }

    public function testAConnectionFailureIsARetryableNetworkErrorNotATimeout()
    {
        $refused = new ConnectException(
            'cURL error 7: Failed to connect',
            new Request('GET', 'https://api.example/'),
            null,
            ['errno' => 7]
        );
        $client = $this->client([$refused], ['api.example' => ['140.82.112.3']]);

        try {
            $client->send('GET', 'https://api.example/');
            $this->fail('A refused connection must fail.');
        } catch (HttpNetworkError $e) {
            $this->assertNotInstanceOf(HttpTimeoutError::class, $e);
            $this->assertSame(ErrorPorts::RETRYABLE, ErrorPorts::classOf($e));
        }
    }

    public function testSendsTheInstallationTimeouts()
    {
        $client = $this->client([new Response(200)], ['api.example' => ['140.82.112.3']]);

        $client->send('GET', 'https://api.example/');

        $this->assertSame(3.0, $this->history[0]['options']['connect_timeout']);
        $this->assertSame(15.0, $this->history[0]['options']['timeout']);
    }

    public function testConnectorLimitsAreCappedAtTheConfiguredMaximum()
    {
        $client = $this->client([new Response(200), new Response(200)], ['api.example' => ['140.82.112.3']]);

        $client->send('GET', 'https://api.example/', [], ['timeoutSeconds' => 20]);
        $client->send('GET', 'https://api.example/', [], ['timeoutSeconds' => 600, 'connectTimeoutSeconds' => 90]);

        $this->assertSame(20.0, $this->history[0]['options']['timeout']);
        $this->assertSame(30.0, $this->history[1]['options']['timeout'], 'the catalog maximum, 30 s');
        $this->assertSame(10.0, $this->history[1]['options']['connect_timeout'], 'the catalog maximum, 10 s');
    }

    public function testTheCatalogDefaultsAreTheDocumentedOnes()
    {
        $client = $this->client([new Response(200)], ['api.example' => ['140.82.112.3']]);

        $client->send('GET', 'https://api.example/');

        $this->assertSame(3.0, $this->history[0]['options']['connect_timeout']);
        $this->assertSame(15.0, $this->history[0]['options']['timeout']);
        $this->assertSame(5242880, (new HttpLimits([], new LimitResolver(LimitCatalog::documented(), new SystemLimitValues())))->maxResponseBytes());
    }

    public function testASettingValueAndAConnectionOverrideChangeTheEffectiveLimit()
    {
        $values = new class extends SystemLimitValues {
            protected function load(): array
            {
                return ['external.totalTimeoutSeconds' => '25'];
            }
        };
        SystemLimitValues::forget();
        $limits = new HttpLimits([], new LimitResolver(LimitCatalog::documented(), $values));

        $this->assertSame(25.0, $limits->timeoutSeconds(), 'the Settings value');
        $connection = LimitScope::system()->withConnection(['external.totalTimeoutSeconds' => 8]);
        $this->assertSame(8.0, $limits->withConnectorLimits([], $connection)->timeoutSeconds(), 'the connection override');
        $tooHigh = LimitScope::system()->withConnection(['external.totalTimeoutSeconds' => 500]);
        $this->assertSame(30.0, $limits->withConnectorLimits([], $tooHigh)->timeoutSeconds(), 'capped at the maximum');
        SystemLimitValues::forget();
    }

    public function testRefusesRequestOptionsTheGuardOwns()
    {
        $client = $this->client([new Response(200)], ['api.example' => ['140.82.112.3']]);

        $this->expectException(\InvalidArgumentException::class);
        $client->send('GET', 'https://api.example/', ['verify' => false, 'allow_redirects' => true]);
    }

    public function testSendsTheTraceparentAndTheIdempotencyKey()
    {
        $di = new Di();
        $di->setShared(CurrentTrace::SERVICE, TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-00f067aa0ba902b7-01'));
        $client = $this->client([new Response(200)], ['api.example' => ['140.82.112.3']], null, [], $di);

        $client->send('POST', 'https://api.example/release', ['json' => ['tag' => 'v1']], [], 'delivery-42');

        $request = $this->history[0]['request'];
        $this->assertMatchesRegularExpression('/^00-' . self::TRACE_ID . '-[0-9a-f]{16}-01$/', $request->getHeaderLine('traceparent'));
        $this->assertSame('delivery-42', $request->getHeaderLine(GuardedHttpClient::IDEMPOTENCY_HEADER));
        $this->assertSame(GuardedHttpClient::USER_AGENT, $request->getHeaderLine('User-Agent'));
        $this->assertSame('{"tag":"v1"}', (string) $request->getBody());
    }

    public function testRecordsAClientSpanWithTheSentTraceparentAndNoPath()
    {
        $exporter = new InMemoryExporter();
        $context = TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-00f067aa0ba902b7-01');
        $di = new Di();
        $di->setShared(CurrentTrace::SERVICE, $context);
        $di->setShared(Tracing::SERVICE, Tracing::withProcessor(new SimpleSpanProcessor($exporter)));
        $client = $this->client([new Response(201)], ['api.example' => ['140.82.112.3']], null, [], $di);

        $client->send('POST', 'https://api.example/repos/secret-token/release', ['json' => ['tag' => 'v1']]);

        $sent = explode('-', $this->history[0]['request']->getHeaderLine('traceparent'));
        $span = $exporter->getSpans()[0];
        $this->assertSame('POST integration', $span->getName());
        $this->assertSame($sent[2], $span->getSpanId());
        $this->assertSame($context->spanId(), $span->getParentSpanId());
        $this->assertSame(201, $span->getAttributes()->get('http.response.status_code'));
        $this->assertStringNotContainsString('secret-token', json_encode($span->getAttributes()->toArray()));
    }

    public function testTheGuardsTraceAndKeyReplaceTheCallersWhateverTheirCase()
    {
        $di = new Di();
        $di->setShared(CurrentTrace::SERVICE, TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-00f067aa0ba902b7-01'));
        $client = $this->client([new Response(200)], ['api.example' => ['140.82.112.3']], null, [], $di);

        $client->send('GET', 'https://api.example/', ['headers' => ['Traceparent' => 'forged', 'idempotency-key' => 'other']], [], 'delivery-42');

        $request = $this->history[0]['request'];
        $this->assertCount(1, $request->getHeader('traceparent'));
        $this->assertNotSame('forged', $request->getHeaderLine('traceparent'));
        $this->assertSame(['delivery-42'], $request->getHeader(GuardedHttpClient::IDEMPOTENCY_HEADER));
    }

    public function testSendsNoTraceOrKeyWhenThereIsNone()
    {
        $client = $this->client([new Response(200)], ['api.example' => ['140.82.112.3']]);

        $client->send('GET', 'https://api.example/', ['headers' => ['User-Agent' => 'connector/2']]);

        $request = $this->history[0]['request'];
        $this->assertFalse($request->hasHeader('traceparent'));
        $this->assertFalse($request->hasHeader(GuardedHttpClient::IDEMPOTENCY_HEADER));
        $this->assertSame('connector/2', $request->getHeaderLine('User-Agent'));
    }

    /**
     * A client over a mock handler and a fixed resolver.
     *
     * @param  array                  $queue    responses or exceptions
     * @param  array                  $dns      host => addresses
     * @param  DestinationPolicy|null $policy
     * @param  array                  $settings the integrations.http settings
     * @param  Di|null                $di       where the trace is looked up; an empty DI by default
     * @param  array                  $limits   the limits config (key => default, maximum) of the catalog
     * @return GuardedHttpClient
     */
    private function client(array $queue, array $dns = [], ?DestinationPolicy $policy = null, array $settings = [], ?Di $di = null, array $limits = [])
    {
        $this->history = [];
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class ($dns) implements HostResolver {
            private $dns;

            public function __construct(array $dns)
            {
                $this->dns = $dns;
            }

            public function resolve(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        };

        return new GuardedHttpClient($policy ?? new DestinationPolicy(), $resolver, new HttpLimits($settings, new LimitResolver(LimitCatalog::fromConfig($limits), new SystemLimitValues())), $handler, $di ?? new Di());
    }

    /**
     * Assert the call is refused before any request is sent.
     *
     * @param  callable $call
     * @return void
     */
    private function expectBlocked(callable $call)
    {
        $sent = count($this->history);
        try {
            $call();
            $this->fail('The destination must be refused.');
        } catch (BlockedDestinationError $e) {
            $this->assertSame(JobError::NON_RETRYABLE, $e->errorClass());
        }
        $this->assertCount($sent, $this->history, 'No request may be sent to a refused destination.');
    }
}
