<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowSnapshot;
use Gaia\Libraries\Workflows\WorkflowVersionGraph;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WorkflowVersionGraph::decode: a stored version snapshot reads back as the nodes and edges a run walks.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowVersionGraphTest extends TestCase
{
    /**
     * @return void
     */
    public function testASnapshotReadsBackAsTheGraphItWasBuiltFrom()
    {
        $nodes = [
            ['id' => 'b', 'name' => 'Comment', 'category' => 'action', 'kind' => 'add_comment',
                'config' => '{"body":"Hi"}', 'positionX' => 10, 'positionY' => null],
            ['id' => 'a', 'name' => null, 'category' => 'trigger', 'kind' => 'issue.created', 'config' => null,
                'positionX' => null, 'positionY' => 5],
        ];
        $edges = [['id' => 'e1', 'fromNodeId' => 'a', 'fromPort' => 'next', 'toNodeId' => 'b']];
        $snapshots = new WorkflowSnapshot();

        $graph = WorkflowVersionGraph::decode($snapshots->encode($snapshots->build($nodes, $edges)));

        $this->assertSame([
            ['id' => 'a', 'name' => null, 'category' => 'trigger', 'kind' => 'issue.created', 'config' => [],
                'positionX' => null, 'positionY' => 5],
            ['id' => 'b', 'name' => 'Comment', 'category' => 'action', 'kind' => 'add_comment',
                'config' => ['body' => 'Hi'], 'positionX' => 10, 'positionY' => null],
        ], $graph['nodes']);
        $this->assertSame($edges, $graph['edges']);
    }

    /**
     * @return void
     */
    public function testAGraphThatIsNotASnapshotReadsAsEmpty()
    {
        $empty = ['nodes' => [], 'edges' => []];

        $this->assertSame($empty, WorkflowVersionGraph::decode(null));
        $this->assertSame($empty, WorkflowVersionGraph::decode('not json'));
        $this->assertSame($empty, WorkflowVersionGraph::decode('{"nodes":[{"name":"no id"}],"edges":[{"id":"e"}]}'));
    }
}
