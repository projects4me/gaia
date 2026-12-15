<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\IntegrationLog;
use Phalcon\Logger\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The integration.call and integration.webhook lines: their fields, and that nothing but those fields is written.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationLogTest extends TestCase
{

    public function testACallLineCarriesTheCallFieldsAndTheTraceId()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('integration.call', [
            'event' => 'integration.call',
            'connector' => 'github',
            'operation' => 'create_issue',
            'connection_id' => 'c1',
            'http_status' => 429,
            'outcome' => 'rate_limited',
            'duration_ms' => 120,
            'retry_after' => '30',
            'trace_id' => '0af7651916cd43dd8448eb211c80319c',
        ]);

        (new IntegrationLog($logger))->call('github', 'create_issue', 'c1', 'rate_limited', 120, 429, '30', '0af7651916cd43dd8448eb211c80319c');
    }

    public function testAnOkCallOmitsWhatItDoesNotHave()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('integration.call', [
            'event' => 'integration.call',
            'connector' => 'github',
            'operation' => 'get_issue',
            'connection_id' => 'c1',
            'outcome' => 'ok',
            'duration_ms' => 5,
        ]);

        (new IntegrationLog($logger))->call('github', 'get_issue', 'c1', 'ok', 5);
    }

    public function testAWebhookLineCarriesTheResultAndNoPayload()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('integration.webhook', [
            'event' => 'integration.webhook',
            'connector' => 'github',
            'connection_id' => 'c1',
            'event_type' => 'issues.opened',
            'result' => 'verified',
        ]);

        (new IntegrationLog($logger))->webhook('github', 'c1', 'issues.opened', IntegrationLog::VERIFIED);
    }

    public function testAFailingLoggerNeverFailsTheCaller()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willThrowException(new \RuntimeException('disk full'));

        (new IntegrationLog($logger))->webhook('github', 'c1', null, IntegrationLog::REJECTED);

        $this->addToAssertionCount(1);
    }
}
