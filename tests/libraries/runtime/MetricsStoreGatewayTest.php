<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\MetricsStoreGateway;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * The metrics store gateway (Reliability §4.3): an instant query of the recorded web p95, failing open with no value
 * when the store is off, down or answers something unreadable.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MetricsStoreGatewayTest extends TestCase
{
    /**
     * @var array
     */
    private $history = [];

    private function gateway(array $responses, string $url = 'http://metrics-store/'): MetricsStoreGateway
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new MetricsStoreGateway($url, new Client(['handler' => $stack]));
    }

    private static function vector(array $values): Response
    {
        $result = array_map(function ($value) {
            return ['metric' => [], 'value' => [1765900000.123, $value]];
        }, $values);

        return new Response(200, [], json_encode(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => $result]]));
    }

    public function testReadsTheRecordedP95WithAnInstantQuery(): void
    {
        $gateway = $this->gateway([self::vector(['1234.5'])]);

        $this->assertSame(1234.5, $gateway->webP95Ms());
        $uri = $this->history[0]['request']->getUri();
        $this->assertSame('/api/v1/query', $uri->getPath());
        parse_str($uri->getQuery(), $query);
        $this->assertSame(MetricsStoreGateway::WEB_P95_QUERY, $query['query']);
        $this->assertSame(MetricsStoreGateway::TIMEOUT_SECONDS, $this->history[0]['options']['timeout']);
    }

    public function testNoSampleGivesNoValue(): void
    {
        $this->assertNull($this->gateway([self::vector([])])->webP95Ms());
        $this->assertNull($this->gateway([self::vector(['NaN'])])->webP95Ms());
    }

    public function testOffGivesNoValueWithoutARequest(): void
    {
        $gateway = $this->gateway([], '');

        $this->assertNull($gateway->webP95Ms());
        $this->assertSame([], $this->history);
    }

    public function testFailuresFailOpen(): void
    {
        $down = new ConnectException('Connection refused', new Request('GET', 'http://metrics-store/api/v1/query'));

        $this->assertNull($this->gateway([$down])->webP95Ms());
        $this->assertNull($this->gateway([new Response(503, [], 'unavailable')])->webP95Ms());
        $this->assertNull($this->gateway([new Response(200, [], 'not json')])->webP95Ms());
        $this->assertNull($this->gateway([new Response(200, [], '{"status":"error","error":"bad query"}')])->webP95Ms());
    }
}
