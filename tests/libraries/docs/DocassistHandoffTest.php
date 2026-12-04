<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Exception\AresRequestException;
use Gaia\Libraries\Docs\DocassistHandoff;
use Gaia\Libraries\Docs\DocassistQueue;
use Gaia\Services\LLM;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DocassistHandoff with the Ares gateway and the row store stubbed: a 202 moves the row to sent, Ares
 * unavailable or refusing moves it to failed with the reason, and a row Ares already moved on is not reported failed.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistHandoffTest extends TestCase
{
    private function row(): object
    {
        return (object) [
            'id' => 'da-1',
            'docId' => 'doc-1',
            'projectId' => 'p-1',
            'kind' => 'review',
            'prompt' => null,
            'agentId' => 'agent-1',
            'requestedBy' => 'user-1',
            'status' => 'queued',
        ];
    }

    public function testA202MovesTheRowToSentAndSendsTheRequesterAsActedFor(): void
    {
        $gateway = $this->createMock(LLM::class);
        $gateway->expects($this->once())->method('requestDocAssist')->with([
            'requestId' => 'da-1',
            'docId' => 'doc-1',
            'projectId' => 'p-1',
            'kind' => 'review',
            'prompt' => null,
            'blockIds' => [],
            'agentId' => 'agent-1',
            'actedFor' => 'user-1',
        ]);
        $queue = $this->createMock(DocassistQueue::class);
        $queue->expects($this->once())->method('leave')->with('da-1', 'sent')->willReturn('sent');

        $outcome = (new DocassistHandoff($gateway, $queue))->send($this->row());

        $this->assertSame(['accepted' => true, 'status' => 'sent', 'reason' => null], $outcome);
    }

    public function testTheStoredSelectionIsSentAsAList(): void
    {
        $row = $this->row();
        $row->kind = 'ask';
        $row->blockIds = '["abc123def456"]';
        $gateway = $this->createMock(LLM::class);
        $gateway->expects($this->once())->method('requestDocAssist')
            ->with($this->callback(fn ($r) => $r['blockIds'] === ['abc123def456']));
        $queue = $this->createMock(DocassistQueue::class);
        $queue->method('leave')->willReturn('sent');

        (new DocassistHandoff($gateway, $queue))->send($row);
    }

    /**
     * @dataProvider failures
     */
    public function testAFailedCallMovesTheRowToFailedWithTheReason(bool $refused, string $reason): void
    {
        $gateway = $this->createMock(LLM::class);
        $gateway->method('requestDocAssist')->willThrowException(new AresRequestException('x', $refused));
        $queue = $this->createMock(DocassistQueue::class);
        $queue->expects($this->once())->method('leave')->with('da-1', 'failed', $reason)->willReturn('failed');

        $outcome = (new DocassistHandoff($gateway, $queue))->send($this->row());

        $this->assertSame(['accepted' => false, 'status' => 'failed', 'reason' => $reason], $outcome);
    }

    public static function failures(): array
    {
        return [
            'timeout or 5xx' => [false, DocassistHandoff::UNAVAILABLE],
            'refused' => [true, DocassistHandoff::REFUSED],
        ];
    }

    public function testARowAresAlreadyMovedOnIsNotReportedFailed(): void
    {
        $gateway = $this->createMock(LLM::class);
        $gateway->method('requestDocAssist')->willThrowException(new AresRequestException('x', false));
        $queue = $this->createMock(DocassistQueue::class);
        $queue->method('leave')->willReturn('running');

        $outcome = (new DocassistHandoff($gateway, $queue))->send($this->row());

        $this->assertSame(['accepted' => true, 'status' => 'running', 'reason' => null], $outcome);
    }

    public function testA202AfterAresMovedTheRowOnKeepsItsStatus(): void
    {
        $gateway = $this->createMock(LLM::class);
        $queue = $this->createMock(DocassistQueue::class);
        $queue->method('leave')->with('da-1', 'sent')->willReturn('done');

        $outcome = (new DocassistHandoff($gateway, $queue))->send($this->row());

        $this->assertSame(['accepted' => true, 'status' => 'done', 'reason' => null], $outcome);
    }
}
