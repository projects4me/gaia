<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\ProtectionLog;
use Phalcon\Logger\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The protection event lines: each carries its event name and exactly its fields, and a failing logger never throws.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ProtectionLogTest extends TestCase
{
    public function testACircuitTransitionLine()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('circuit.transition', [
            'event' => 'circuit.transition',
            'connection_id' => 'c1',
            'connector' => 'github',
            'from' => 'closed',
            'to' => 'open',
        ]);

        (new ProtectionLog($logger))->circuit('c1', 'github', 'closed', 'open');
    }

    public function testARateLimitWaitLine()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('ratelimit.wait', [
            'event' => 'ratelimit.wait',
            'connector' => 'github',
            'connection_id' => 'c1',
            'wait_seconds' => '3',
        ]);

        (new ProtectionLog($logger))->rateLimitWait('github', 'c1', '3');
    }

    public function testABudgetRefusalLine()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('workflow.budget_refused', [
            'event' => 'workflow.budget_refused',
            'workflow_id' => 'w1',
            'reason' => 'budget_runs',
        ]);

        (new ProtectionLog($logger))->budgetRefused('w1', 'budget_runs');
    }

    public function testABackpressureLineListsTheReasons()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('backpressure.state', [
            'event' => 'backpressure.state',
            'state' => 'on',
            'level' => 'ceiling',
            'reasons' => 'dbPool,queueCeiling',
        ]);

        (new ProtectionLog($logger))->backpressure('on', 'ceiling', ['dbPool', 'queueCeiling']);
    }

    public function testABulkRefusalLine()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('bulk.refused', [
            'event' => 'bulk.refused',
            'queued' => 500,
            'ceiling' => 400,
        ]);

        (new ProtectionLog($logger))->bulkRefused(500, 400);
    }

    public function testAFailingLoggerNeverThrows()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willThrowException(new \RuntimeException('disk full'));

        (new ProtectionLog($logger))->bulkRefused(1, 1);
        $this->addToAssertionCount(1);
    }
}
