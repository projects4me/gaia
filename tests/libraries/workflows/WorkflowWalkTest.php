<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\RunStatus;
use Gaia\Libraries\Workflows\WorkflowGraphSource;
use Gaia\Libraries\Workflows\WorkflowWalk;
use PHPUnit\Framework\TestCase;

/**
 * Tests how the walk reads a graph with parallel branches: a port leads to a list of nodes, a join counts the edges
 * into it, and a single-path walk stops at a split with branches.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowWalkTest extends TestCase
{
    public function testASplitsPortLeadsToEachBranch()
    {
        $walk = new WorkflowWalk($this->parallel());

        $this->assertSame(['a', 'b'], $walk->targets('g', 'split', 'out'));
        $this->assertSame('a', $walk->next('g', 'split', 'out'));
        $this->assertSame(['join'], $walk->targets('g', 'a', 'next'));
        $this->assertSame([], $walk->targets('g', 'join', 'done'));
        $this->assertNull($walk->next('g', 'join', 'done'));
        $this->assertSame(2, $walk->incoming('g', 'join'));
        $this->assertSame(1, $walk->incoming('g', 'a'));
    }

    public function testASinglePathWalkStopsAtASplitWithBranches()
    {
        $taken = [];
        $take = function (array $node) use (&$taken) {
            $taken[] = $node['id'];

            return ['status' => RunStatus::COMPLETED, 'port' => $node['id'] === 'split' ? 'out' : 'next', 'error' => null];
        };

        list($status, $error) = (new WorkflowWalk($this->parallel()))->from('g', 'split', 1, $take);

        $this->assertSame(RunStatus::FAILED, $status);
        $this->assertSame('A walk follows one path; it cannot follow the parallel branches of node split.', $error);
        $this->assertSame(['split'], $taken);
    }

    private function parallel(): WorkflowGraphSource
    {
        return new class implements WorkflowGraphSource {
            public function nodes($graphId)
            {
                return [['id' => 'split'], ['id' => 'a'], ['id' => 'b'], ['id' => 'join']];
            }

            public function edges($graphId)
            {
                return [
                    ['fromNodeId' => 'split', 'fromPort' => 'out', 'toNodeId' => 'a'],
                    ['fromNodeId' => 'split', 'fromPort' => 'out', 'toNodeId' => 'b'],
                    ['fromNodeId' => 'a', 'fromPort' => 'next', 'toNodeId' => 'join'],
                    ['fromNodeId' => 'b', 'fromPort' => 'next', 'toNodeId' => 'join'],
                ];
            }
        };
    }
}
