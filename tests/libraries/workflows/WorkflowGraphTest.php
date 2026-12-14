<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowGraph;
use PHPUnit\Framework\TestCase;

/**
 * Tests the workflow graph checks: one trigger, valid and free ports (error
 * ports included), every port connected (error ports optional), every node
 * reached, and no loops.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowGraphTest extends TestCase
{
    /**
     * The ports of the Run agent node `run`, as an unknown port's error lists them: its outcomes, then its error ports.
     */
    private const RUN_PORTS = '(done, needs_input, blocked, failed, limit, error, error:retryable, error:non_retryable,'
        . ' error:needs_attention, error:timeout).';

    public function testAcceptsAGraphWhosePortsAllLeadSomewhere()
    {
        $this->assertSame([], $this->graph()->errors($this->nodes(), $this->edges()));
    }

    public function testRequiresExactlyOneTrigger()
    {
        $nodes = $this->nodes();
        $nodes[] = $this->node('t2', 'trigger', 'issue.created');

        $errors = $this->graph()->errors($nodes, $this->edges());

        $this->assertContains('A workflow needs exactly one trigger; it has 2.', $errors);
        $this->assertContains(
            'A workflow needs exactly one trigger; it has 0.',
            $this->graph()->errors([$this->node('end', 'action', 'end')], [])
        );
    }

    public function testReportsAnUnconnectedPortAndAnUnreachedNode()
    {
        $edges = array_values(array_filter($this->edges(), function ($edge) {
            return $edge['fromPort'] !== 'blocked';
        }));
        $nodes = array_merge($this->nodes(), [$this->node('lost', 'action', 'end')]);

        $errors = $this->graph()->errors($nodes, $edges);

        $this->assertContains(
            "Port 'blocked' of node 'run' is not connected; connect it or end it with an end node.",
            $errors
        );
        $this->assertContains("node 'lost' is not reached from the trigger.", $errors);
    }

    public function testRejectsALoop()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('a', 'action', 'set_status', ['status' => 'Open']),
            $this->node('b', 'action', 'add_comment', ['body' => 'x']),
        ];
        $edges = [
            $this->edge('t', 'next', 'a'),
            $this->edge('a', 'next', 'b'),
            $this->edge('b', 'next', 'a'),
        ];

        $this->assertContains('A workflow cannot loop back on itself.', $this->graph()->errors($nodes, $edges));
    }

    public function testSwitchHasAPortPerCaseAndDefault()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('s', 'condition', 'switch', ['cases' => [
                ['key' => 'bug', 'conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => 'Bug']]],
            ]]),
            $this->node('end', 'action', 'end'),
        ];
        $edges = [$this->edge('t', 'next', 's'), $this->edge('s', 'bug', 'end')];

        $this->assertSame(
            ["Port 'default' of node 's' is not connected; connect it or end it with an end node."],
            $this->graph()->errors($nodes, $edges)
        );
    }

    public function testAskUserHasATimeoutPortOnlyWithADeadline()
    {
        $nodes = function (array $config) {
            return [
                $this->node('t', 'trigger', 'issue.created'),
                $this->node('ask', 'actor', 'ask_user', ['userId' => 'u', 'question' => 'OK?'] + $config),
                $this->node('end', 'action', 'end'),
            ];
        };
        $edges = [
            $this->edge('t', 'next', 'ask'), $this->edge('ask', 'replied', 'end'), $this->edge('ask', 'reassigned', 'end'),
        ];

        $this->assertSame([], $this->graph()->errors($nodes([]), $edges), 'without a deadline the ports are unchanged');
        $this->assertSame(
            ["Port 'timeout' of node 'ask' is not connected; connect it or end it with an end node."],
            $this->graph()->errors($nodes(['deadline' => 'PT1H']), $edges)
        );
        $edges[] = $this->edge('ask', 'timeout', 'end');
        $this->assertSame([], $this->graph()->errors($nodes(['deadline' => 'PT1H']), $edges));
    }

    /**
     * @dataProvider invalidEdges
     */
    public function testRejectsAnEdgeThatDoesNotFit(array $edge, $message)
    {
        $errors = $this->graph()->edgeErrors($this->nodes(), [$this->edge('t', 'next', 'run')], $edge);

        $this->assertContains($message, $errors);
    }

    public static function invalidEdges()
    {
        return [
            'unknown port' => [self::edge('run', 'maybe', 'end'), "'maybe' is not a port of node 'run' " . self::RUN_PORTS],
            'unknown error class' => [self::edge('run', 'error:other', 'end'), "'error:other' is not a port of node 'run' " . self::RUN_PORTS],
            'trigger has no error port' => [self::edge('t', 'error', 'end'), "'error' is not a port of node 't' (next)."],
            'end has no ports' => [self::edge('end', 'next', 'run'), "'next' is not a port of node 'end'; it has none."],
            'port in use' => [self::edge('t', 'next', 'end'), "Port 'next' of node 't' is already connected."],
            'into trigger' => [self::edge('run', 'done', 't'), 'An edge cannot lead into the trigger.'],
            'to itself' => [self::edge('run', 'done', 'run'), 'An edge cannot join a node to itself.'],
            'other workflow' => [self::edge('run', 'done', 'elsewhere'), 'An edge must join two nodes of the same workflow.'],
        ];
    }

    public function testAnActionOrActorMayHaveErrorPortsThatNeedNotBeConnected()
    {
        $nodes = array_merge($this->nodes(), [
            $this->node('note', 'action', 'add_comment', ['body' => 'Failed']),
            $this->node('note2', 'action', 'add_comment', ['body' => 'Failed again']),
        ]);
        $edges = array_merge($this->edges(), [
            $this->edge('run', 'error:non_retryable', 'note'),
            $this->edge('run', 'error', 'note2'),
            $this->edge('note', 'next', 'end'),
            $this->edge('note2', 'next', 'end'),
        ]);

        $this->assertSame([], $this->graph()->errors($nodes, $edges), 'error ports are taken and the others left free');
        $this->assertContains(
            "Port 'error' of node 'run' is already connected.",
            $this->graph()->edgeErrors($nodes, $edges, $this->edge('run', 'error', 'end'))
        );
    }

    public function testAConditionHasNoErrorPorts()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('f', 'condition', 'filter', ['conditions' => [['field' => 'a', 'operator' => 'eq', 'value' => 'b']]]),
            $this->node('end', 'action', 'end'),
        ];

        $this->assertContains(
            "'error' is not a port of node 'f' (pass, fail).",
            $this->graph()->edgeErrors($nodes, [], $this->edge('f', 'error', 'end'))
        );
    }

    public function testRejectsAnEdgeThatClosesALoop()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('a', 'action', 'set_status', ['status' => 'Open']),
            $this->node('b', 'action', 'add_comment', ['body' => 'x']),
        ];
        $others = [$this->edge('t', 'next', 'a'), $this->edge('a', 'next', 'b')];

        $this->assertSame(
            ['This edge would make the workflow loop back on itself.'],
            $this->graph()->edgeErrors($nodes, $others, $this->edge('b', 'next', 'a'))
        );
        $this->assertSame([], $this->graph()->edgeErrors($nodes, [$this->edge('t', 'next', 'a')], $this->edge('a', 'next', 'b')));
    }

    /**
     * Trigger -> run agent, every outcome ending at the end node.
     *
     * @return array
     */
    public function testAcceptsASplitIntoBranchesThatAJoinBringsTogether()
    {
        foreach ([['mode' => 'all'], ['mode' => 'any'], ['mode' => 'n', 'count' => '2']] as $config) {
            $this->assertSame([], $this->graph()->errors(...$this->parallel($config)), json_encode($config));
        }
    }

    public function testOnlyASplitFansOut()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('a', 'action', 'set_status', ['status' => 'Open']),
            $this->node('b', 'action', 'set_status', ['status' => 'Done']),
        ];
        $edges = [$this->edge('t', 'next', 'a'), $this->edge('t', 'next', 'b')];

        $this->assertContains("Port 'next' of node 't' is already connected.", $this->graph()->errors($nodes, $edges));
        $this->assertSame(
            [],
            $this->graph()->edgeErrors(
                $this->parallel(['mode' => 'all'])[0],
                [$this->edge('split', 'out', 'a')],
                $this->edge('split', 'out', 'b')
            ),
            'a split leads to several nodes'
        );
        $this->assertSame(
            ["Port 'out' of node 'split' already leads to node 'a'."],
            $this->graph()->edgeErrors(
                $this->parallel(['mode' => 'all'])[0],
                [$this->edge('split', 'out', 'a')],
                $this->edge('split', 'out', 'a')
            )
        );
    }

    public function testRefusesASplitIntoOneBranch()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('split', 'flow', 'parallel_split'),
            $this->node('end', 'action', 'end'),
        ];
        $edges = [$this->edge('t', 'next', 'split'), $this->edge('split', 'out', 'end')];

        $this->assertContains(
            "node 'split' splits into 1 branch; a split needs two or more.",
            $this->graph()->errors($nodes, $edges)
        );
    }

    public function testRefusesAJoinWithFewerThanTwoIncomingEdges()
    {
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('join', 'flow', 'join', ['mode' => 'all']),
            $this->node('end', 'action', 'end'),
        ];
        $edges = [$this->edge('t', 'next', 'join'), $this->edge('join', 'done', 'end')];

        $this->assertContains(
            "node 'join' joins 1 branch(es); a join needs two or more.",
            $this->graph()->errors($nodes, $edges)
        );
    }

    public function testRefusesACountAboveTheIncomingEdges()
    {
        $this->assertContains(
            "node 'join' waits for 3 branches but only 2 lead into it.",
            $this->graph()->errors(...$this->parallel(['mode' => 'n', 'count' => '3']))
        );
    }

    public function testRefusesAJoinOfBranchesThatAreNotFromOneSplit()
    {
        // A filter's two ports into a join: only one of them is ever taken, so the join would wait forever.
        $nodes = [
            $this->node('t', 'trigger', 'issue.created'),
            $this->node('f', 'condition', 'filter', ['conditions' => [
                ['field' => 'type', 'operator' => 'equals', 'value' => 'Bug'],
            ]]),
            $this->node('join', 'flow', 'join', ['mode' => 'all']),
            $this->node('end', 'action', 'end'),
        ];
        $edges = [
            $this->edge('t', 'next', 'f'),
            $this->edge('f', 'pass', 'join'),
            $this->edge('f', 'fail', 'join'),
            $this->edge('join', 'done', 'end'),
        ];

        $this->assertContains(
            "node 'join' must join different branches of one parallel split.",
            $this->graph()->errors($nodes, $edges)
        );
    }

    public function testRefusesParallelBranchesThatMeetWithoutAJoin()
    {
        list($nodes, $edges) = $this->parallel(['mode' => 'all']);
        $nodes[] = $this->node('c', 'action', 'set_status', ['status' => 'Closed']);
        $edges = array_values(array_filter($edges, function ($edge) {
            return $edge['toNodeId'] !== 'join' && $edge['fromNodeId'] !== 'join';
        }));
        $edges[] = $this->edge('a', 'next', 'c');
        $edges[] = $this->edge('b', 'next', 'c');
        $edges[] = $this->edge('c', 'next', 'end');
        $nodes = array_values(array_filter($nodes, function ($node) {
            return $node['id'] !== 'join';
        }));

        $this->assertContains(
            "node 'c' is reached from parallel branches; bring them together with a join first.",
            $this->graph()->errors($nodes, $edges)
        );
    }

    /**
     * A split into two set_status branches, brought together by a join.
     *
     * @param  array $join The join's config
     * @return array [nodes, edges]
     */
    private function parallel(array $join)
    {
        return [
            [
                $this->node('t', 'trigger', 'issue.created'),
                $this->node('split', 'flow', 'parallel_split'),
                $this->node('a', 'action', 'set_status', ['status' => 'Open']),
                $this->node('b', 'action', 'set_status', ['status' => 'Done']),
                $this->node('join', 'flow', 'join', $join),
                $this->node('end', 'action', 'end'),
            ],
            [
                $this->edge('t', 'next', 'split'),
                $this->edge('split', 'out', 'a'),
                $this->edge('split', 'out', 'b'),
                $this->edge('a', 'next', 'join'),
                $this->edge('b', 'next', 'join'),
                $this->edge('join', 'done', 'end'),
            ],
        ];
    }

    private function nodes()
    {
        return [
            $this->node('t', 'trigger', 'issue.assignee.changed'),
            $this->node('run', 'actor', 'run_agent', ['agentId' => 'agent-1']),
            $this->node('end', 'action', 'end'),
        ];
    }

    /**
     * @return array
     */
    private function edges()
    {
        $edges = [$this->edge('t', 'next', 'run')];
        foreach (['done', 'needs_input', 'blocked', 'failed', 'limit'] as $port) {
            $edges[] = $this->edge('run', $port, 'end');
        }

        return $edges;
    }

    private function node($id, $category, $kind, array $config = [])
    {
        return ['id' => $id, 'name' => $id, 'category' => $category, 'kind' => $kind, 'config' => $config];
    }

    private static function edge($from, $port, $to)
    {
        return ['id' => "{$from}-{$port}", 'fromNodeId' => $from, 'fromPort' => $port, 'toNodeId' => $to];
    }

    private function graph()
    {
        return new WorkflowGraph();
    }
}
