<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\BlockerGrouping;
use PHPUnit\Framework\TestCase;

/**
 * Which blocks of one signature share a blocker issue (Agent runtime D-005).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockerGroupingTest extends TestCase
{
    public function testOneBlockWithoutARecordedBlockerGetsNone()
    {
        $this->assertNull((new BlockerGrouping())->decide([$this->block('b1', 'i1', '10:00')], null));
    }

    public function testBlocksOfOneIssueGetNoBlocker()
    {
        $blocks = [$this->block('b1', 'i1', '10:00'), $this->block('b2', 'i1', '10:05')];

        $this->assertNull((new BlockerGrouping())->decide($blocks, null));
    }

    public function testBlocksOnTwoIssuesNeedANewBlockerInTheIssueBlockedFirst()
    {
        $plan = (new BlockerGrouping())->decide([
            $this->block('b2', 'i2', '10:05'),
            $this->block('b1', 'i1', '10:00'),
            $this->block('b3', 'i3', '10:10'),
        ], null);

        $this->assertNull($plan['blockerIssueId']);
        $this->assertSame('i1', $plan['firstIssueId']);
        $this->assertSame(['b1', 'b2', 'b3'], array_column($plan['members'], 'id'));
    }

    public function testARecordedBlockerIsReusedEvenForOneBlock()
    {
        $plan = (new BlockerGrouping())->decide([$this->block('b3', 'i3', '10:10')], 'bug1');

        $this->assertSame('bug1', $plan['blockerIssueId']);
        $this->assertSame(['b3'], array_column($plan['members'], 'id'));
    }

    public function testARecordedBlockerTakesBlocksWithoutOneOrWithIt()
    {
        $plan = (new BlockerGrouping())->decide([
            $this->block('b1', 'i1', '10:00', 'bug1'),
            $this->block('b2', 'i2', '10:05', 'other'),
            $this->block('b3', 'i3', '10:10'),
        ], 'bug1');

        $this->assertSame(['b1', 'b3'], array_column($plan['members'], 'id'));
    }

    public function testTheBlockerIssueNeverBlocksItself()
    {
        $plan = (new BlockerGrouping())->decide([
            $this->block('b1', 'bug1', '10:00'),
            $this->block('b2', 'i2', '10:05'),
        ], 'bug1');

        $this->assertSame(['b2'], array_column($plan['members'], 'id'));
        $this->assertNull((new BlockerGrouping())->decide([$this->block('b1', 'bug1', '10:00')], 'bug1'));
    }

    public function testANewBlockerLeavesBlocksWaitingForAnotherOpenBlocker()
    {
        $plan = (new BlockerGrouping())->decide([
            $this->block('b1', 'i1', '10:00', 'bug9'),
            $this->block('b2', 'i2', '10:05'),
            $this->block('b3', 'i3', '10:10'),
        ], null);

        $this->assertNull($plan['blockerIssueId']);
        $this->assertSame('i2', $plan['firstIssueId']);
        $this->assertSame(['b2', 'b3'], array_column($plan['members'], 'id'));
        $this->assertNull((new BlockerGrouping())->decide([
            $this->block('b1', 'i1', '10:00', 'bug9'),
            $this->block('b2', 'i2', '10:05'),
        ], null));
    }

    /**
     * @param  string      $id
     * @param  string      $issueId
     * @param  string      $time
     * @param  string|null $blockerIssueId
     * @return array
     */
    private function block(string $id, string $issueId, string $time, ?string $blockerIssueId = null): array
    {
        return [
            'id' => $id,
            'issueId' => $issueId,
            'blockerIssueId' => $blockerIssueId,
            'firstBlockedAt' => '2026-12-27 ' . $time . ':00',
        ];
    }
}
