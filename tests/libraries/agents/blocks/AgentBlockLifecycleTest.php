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

    public function testEachMoveWritesItsEventAndRetryDueNone()
    {
        $lifecycle = new AgentBlockLifecycle();

        $this->assertSame('blocked', $lifecycle->eventKind('open'));
        $this->assertSame('retried', $lifecycle->eventKind('retrying'));
        $this->assertSame('escalated', $lifecycle->eventKind('escalated'));
        $this->assertSame('resolved', $lifecycle->eventKind('resolved'));
        $this->assertNull($lifecycle->eventKind('retry_due'));
    }
}
