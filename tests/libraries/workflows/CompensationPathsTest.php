<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowGraph;
use PHPUnit\Framework\TestCase;

/**
 * Tests the publish checks of compensation paths (Workflows D-009): the optional `compensate` port of an action, a
 * path of actions only, without error or compensate ports, reached only from its `compensate` edge.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Tests\Libraries\Workflows
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CompensationPathsTest extends TestCase
{
    public function testAnActionMayHaveACompensationPathThatNeedNotBeConnected()
    {
        $this->assertSame([], $this->graph()->errors($this->nodes(), $this->edges()), 'compensation paths');
        $plain = array_values(array_filter($this->edges(), function (array $edge) {
            return strpos($edge['toNodeId'], 'undo') !== 0;
        }));
        $nodes = array_values(array_filter($this->nodes(), function (array $node) {
            return strpos($node['id'], 'undo') !== 0;
        }));
        $this->assertSame([], $this->graph()->errors($nodes, $plain), 'compensate is optional');
    }

    public function testTwoCompensationPathsMayEndAtOneEnd()
    {
        $edges = $this->replaced($this->edges(), 'undoB-next', $this->edge('undoB', 'next', 'undoEnd'));
        $nodes = array_values(array_filter($this->nodes(), function (array $node) {
            return $node['id'] !== 'undoEndB';
        }));

        $this->assertSame([], $this->graph()->errors($nodes, $edges));
    }

    /**
     * @dataProvider withoutACompensatePort
     */
    public function testOnlyAnActionOtherThanEndHasACompensatePort($from, $message)
    {
        $nodes = array_merge($this->nodes(), [$this->node('ask', 'actor', 'ask_user', ['assigneeId' => 'u1'])]);

        $this->assertContains($message, $this->graph()->edgeErrors($nodes, [], $this->edge($from, 'compensate', 'undoA')));
    }

    public static function withoutACompensatePort()
    {
        return [
            'trigger' => ['t', "'compensate' is not a port of node 't' (next)."],
            'end' => ['end', "'compensate' is not a port of node 'end'; it has none."],
            'actor' => ['ask', "'compensate' is not a port of node 'ask' (replied, reassigned, error, error:retryable,"
                . ' error:non_retryable, error:needs_attention, error:timeout).'],
        ];
    }

    public function testACompensationPathHoldsOnlyActions()
    {
        $nodes = array_merge($this->nodes(), [$this->node('check', 'condition', 'filter', ['conditions' => []])]);
        $edges = $this->replaced($this->edges(), 'undoA-next', $this->edge('undoA', 'next', 'check'));
        $edges[] = $this->edge('check', 'pass', 'undoEnd');
        $edges[] = $this->edge('check', 'fail', 'undoEnd');

        $this->assertContains(
            "node 'check' is on a compensation path, which may hold only actions.",
            $this->graph()->errors($nodes, $edges)
        );
    }

    public function testACompensationPathHasNoErrorOrCompensatePorts()
    {
        $nodes = array_merge($this->nodes(), [$this->node('undoMore', 'action', 'add_comment', ['body' => 'x'])]);
        $edges = array_merge($this->edges(), [
            $this->edge('undoA', 'error', 'undoMore'),
            $this->edge('undoMore', 'next', 'undoEnd'),
        ]);

        $this->assertContains(
            "node 'undoA' is on a compensation path, which cannot have error or compensate ports.",
            $this->graph()->errors($nodes, $edges)
        );
    }

    public function testACompensationPathIsReachedOnlyFromItsCompensatePort()
    {
        $edges = $this->replaced($this->edges(), 'b-next', $this->edge('b', 'next', 'undoA'));

        $errors = $this->graph()->errors($this->nodes(), $edges);

        $this->assertContains(
            "node 'undoA' is on a compensation path, which may be reached only from its compensate port.",
            $errors
        );
        $this->assertContains("node 'undoA' starts a compensation path, so no other edge may lead into it.", $errors);
    }

    public function testACompensationPathDoesNotEndAtTheRunsOwnEnd()
    {
        $edges = $this->replaced($this->edges(), 'undoA-next', $this->edge('undoA', 'next', 'end'));

        $this->assertContains(
            "node 'end' is on a compensation path, which may be reached only from its compensate port.",
            $this->graph()->errors($this->nodes(), $edges)
        );
    }

    /**
     * Trigger t, then actions a and b, then end; a and b each have a compensation path (undoA, undoB), each to its
     * own end.
     *
     * @return array
     */
    private function nodes()
    {
        return [
            $this->node('t', 'trigger', 'issue.assignee.changed'),
            $this->node('a', 'action', 'set_field', ['field' => 'title', 'value' => 'x']),
            $this->node('b', 'action', 'add_comment', ['body' => 'Done']),
            $this->node('end', 'action', 'end'),
            $this->node('undoA', 'action', 'set_field', ['field' => 'title', 'value' => 'y']),
            $this->node('undoEnd', 'action', 'end'),
            $this->node('undoB', 'action', 'add_comment', ['body' => 'Undone']),
            $this->node('undoEndB', 'action', 'end'),
        ];
    }

    /**
     * @return array
     */
    private function edges()
    {
        return [
            $this->edge('t', 'next', 'a'),
            $this->edge('a', 'next', 'b'),
            $this->edge('b', 'next', 'end'),
            $this->edge('a', 'compensate', 'undoA'),
            $this->edge('undoA', 'next', 'undoEnd'),
            $this->edge('b', 'compensate', 'undoB'),
            $this->edge('undoB', 'next', 'undoEndB'),
        ];
    }

    /**
     * @param  array  $edges
     * @param  string $id
     * @param  array  $edge
     * @return array The edges with the one of the id replaced by the edge.
     */
    private function replaced(array $edges, $id, array $edge)
    {
        return array_map(function (array $old) use ($id, $edge) {
            return $old['id'] === $id ? $edge : $old;
        }, $edges);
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
