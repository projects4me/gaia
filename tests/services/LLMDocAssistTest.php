<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Services;

use Gaia\Exception\AresRequestException;
use Gaia\Services\LLM;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the doc assist hand-off to Clio in Ares (LLM::requestDocAssist), with the HTTP layer mocked: no
 * network is used.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LLMDocAssistTest extends TestCase
{
    const PROMPT = 'secret prompt text 7f3a';

    private array $history = [];

    /**
     * @var string|false
     */
    private $previousLog;

    /**
     * @var string
     */
    private $log;

    protected function setUp(): void
    {
        $this->log = tempnam(sys_get_temp_dir(), 'llm-log');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousLog);
        @unlink($this->log);
    }

    private function service(array $queue): LLM
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));
        return new LLM(new Client(['handler' => $stack]));
    }

    private function request(): array
    {
        return [
            'requestId' => 'da-1',
            'docId' => 'doc-1',
            'projectId' => 'p-1',
            'kind' => 'ask',
            'prompt' => self::PROMPT,
            'agentId' => 'agent-1',
            'actedFor' => 'user-1',
            'extra' => 'not sent',
        ];
    }

    public function testTheSelectionsBlockIdsAreForwarded(): void
    {
        $request = $this->request();
        $request['blockIds'] = ['abc123def456', 'zyx987wvu654'];
        $this->service([new Response(202, [], '{}')])->requestDocAssist($request);

        $body = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame(['abc123def456', 'zyx987wvu654'], $body['blockIds']);
    }

    public function testA202PostsTheRequestToClioWithShortTimeouts(): void
    {
        $this->service([new Response(202, [], '{"accepted":true}')])->requestDocAssist($this->request());

        $this->assertCount(1, $this->history);
        $sent = $this->history[0]['request'];
        $this->assertSame('POST', $sent->getMethod());
        $this->assertSame('/clio/requests', $sent->getUri()->getPath());
        $this->assertSame([
            'requestId' => 'da-1',
            'docId' => 'doc-1',
            'projectId' => 'p-1',
            'kind' => 'ask',
            'prompt' => self::PROMPT,
            'agentId' => 'agent-1',
            'actedFor' => 'user-1',
            'blockIds' => [],
        ], json_decode((string) $sent->getBody(), true));
        $options = $this->history[0]['options'];
        $this->assertSame(LLM::DOC_ASSIST_CONNECT_TIMEOUT, $options['connect_timeout']);
        $this->assertSame(LLM::DOC_ASSIST_TIMEOUT, $options['timeout']);
    }

    /**
     * @dataProvider failures
     */
    public function testFailuresThrowAndSayWhetherAresRefused(array $queue, bool $refused): void
    {
        try {
            $this->service($queue)->requestDocAssist($this->request());
            $this->fail('Expected AresRequestException');
        } catch (AresRequestException $e) {
            $this->assertSame($refused, $e->isRefused());
            $this->assertStringNotContainsString(self::PROMPT, $e->getMessage());
        }
        $this->assertStringNotContainsString(self::PROMPT, (string) file_get_contents($this->log));
    }

    public static function failures(): array
    {
        $request = new Request('POST', 'http://ares/clio/requests');
        return [
            'timeout' => [[new ConnectException('cURL error 28: timed out', $request)], false],
            '500' => [[new Response(500)], false],
            '503' => [[new Response(503)], false],
            '429' => [[new Response(429)], false],
            '408' => [[new Response(408)], false],
            '404' => [[new Response(404, [], '{"detail":"Not Found"}')], true],
            '422' => [[new Response(422, [], '{"detail":"bad"}')], true],
            '200 instead of 202' => [[new Response(200, [], '{}')], true],
        ];
    }
}
