<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockLifecycle;
use PHPUnit\Framework\TestCase;

/**
 * Tests AgentBlockLifecycle (Agent runtime D-001): which status moves are allowed and the event each writes.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockLifecycleTest extends TestCase
{
    public function testAnUnresolvedBlockMayMoveToAnyOtherStatus()
    {
        $lifecycle = new AgentBlockLifecycle();

        $this->assertTrue($lifecycle->canMove('open', 'retry_due'));
        $this->assertTrue($lifecycle->canMove('retry_due', 'retrying'));
        $this->assertTrue($lifecycle->canMove('retrying', 'open'));
        $this->assertTrue($lifecycle->canMove('escalated', 'resolved'));
    }

    public function testResolvedIsFinalAndUnknownStatusesAreRefused()
    {
        $lifecycle = new AgentBlockLifecycle();

        $this->assertFalse($lifecycle->canMove('resolved', 'open'));
        $this->assertFalse($lifecycle->canMove('open', 'open'));
        $this->assertFalse($lifecycle->canMove('open', 'paused'));
    }

    public function testEachMoveWritesItsEvent()
    {
        $lifecycle = new AgentBlockLifecycle();

        $this->assertSame('blocked', $lifecycle->eventKind('retrying', 'open'));
        $this->assertSame('escalated', $lifecycle->eventKind('open', 'escalated'));
        $this->assertSame('resolved', $lifecycle->eventKind('retry_due', 'resolved'));
        $this->assertNull($lifecycle->eventKind('open', 'open'));
    }

    public function testEnteringARetryStatusStartsARetryAndMovingBetweenThemDoesNot()
    {
        $lifecycle = new AgentBlockLifecycle();

        $this->assertSame('retried', $lifecycle->eventKind('open', 'retry_due'));
        $this->assertSame('retried', $lifecycle->eventKind('escalated', 'retrying'));
        $this->assertTrue($lifecycle->startsRetry('open', 'retry_due'));
        $this->assertNull($lifecycle->eventKind('retry_due', 'retrying'));
        $this->assertNull($lifecycle->eventKind('retrying', 'retry_due'));
        $this->assertFalse($lifecycle->startsRetry('retry_due', 'retrying'));
        $this->assertFalse($lifecycle->startsRetry('open', 'escalated'));
    }
}
