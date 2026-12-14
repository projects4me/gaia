<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Follows a workflow's edges from a node: takes a step at each node and goes
 * on by the port the step chose, until a step fails, waits, ends the run or
 * the run is too long. What a step does (carry the node out or only simulate
 * it) is the caller's, so a real run and a test run take the same path.
 *
 * A port leads to a list of nodes: several only from a parallel split (WorkflowGraph refuses fan-out from any other
 * node at publish). A walk follows one path, so it stops at a split with branches: durable runs take each branch as
 * a token of its own (WorkflowStepJob).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowWalk
{
    /**
     * @var WorkflowGraphSource
     */
    private $graph;

    /**
     * @param WorkflowGraphSource|null $graph Runs walk their pinned version (WorkflowVersionGraph); the live draft
     *                                        (WorkflowGraphReader) by default.
     */
    public function __construct(?WorkflowGraphSource $graph = null)
    {
        $this->graph = $graph ?: new WorkflowGraphReader();
    }

    /**
     * Takes the steps from a node on.
     *
     * @param  string   $graphId    The graph's id in the source: a version id, or a workflow id for the draft.
     * @param  string   $nodeId
     * @param  int      $first      The sequence number of the first step.
     * @param  callable $take       fn(array $node, int $sequence): array the step (status, port, error).
     * @return array [run status, error]
     */
    public function from($graphId, $nodeId, $first, callable $take)
    {
        list($nodes, $next) = $this->graphOf($graphId);

        $max = CascadeLimits::maxRunSteps();
        // Sequence numbers count from 1 over the whole run, so the limit holds across resumes and timers.
        for ($sequence = $first; $sequence <= $max; $sequence++) {
            if (!isset($nodes[$nodeId])) {
                return [RunStatus::FAILED, "Node {$nodeId} is not in the workflow."];
            }

            $step = $take($nodes[$nodeId], $sequence);

            if ($step['status'] === RunStatus::FAILED) {
                return [RunStatus::FAILED, $step['error']];
            }
            if ($step['status'] === RunStatus::WAITING) {
                return [RunStatus::WAITING, null];
            }
            if ($step['port'] === null || !isset($next[$nodeId][$step['port']])) {
                return [RunStatus::COMPLETED, null];
            }
            if (count($next[$nodeId][$step['port']]) > 1) {
                return [
                    RunStatus::FAILED,
                    "A walk follows one path; it cannot follow the parallel branches of node {$nodeId}.",
                ];
            }
            $nodeId = $next[$nodeId][$step['port']][0];
        }

        return [RunStatus::FAILED, 'The run took more than ' . $max . ' steps.'];
    }

    /**
     * The node a port of a node leads to: the first, for a split's port.
     *
     * @param  string $graphId
     * @param  string $nodeId
     * @param  string $port
     * @return string|null Null when the port leads nowhere.
     */
    public function next($graphId, $nodeId, $port)
    {
        $targets = $this->targets($graphId, $nodeId, $port);

        return $targets === [] ? null : $targets[0];
    }

    /**
     * Every node a port of a node leads to, in edge order: one, or for a parallel split's port one per branch.
     *
     * @param  string $graphId
     * @param  string $nodeId
     * @param  string $port
     * @return string[] Empty when the port leads nowhere.
     */
    public function targets($graphId, $nodeId, $port)
    {
        list(, $next) = $this->graphOf($graphId);

        return isset($next[$nodeId][$port]) ? $next[$nodeId][$port] : [];
    }

    /**
     * How many edges lead into a node: the branches a join brings together.
     *
     * @param  string $graphId
     * @param  string $nodeId
     * @return int
     */
    public function incoming($graphId, $nodeId)
    {
        $count = 0;
        foreach ($this->graph->edges($graphId) as $edge) {
            if ($edge['toNodeId'] === $nodeId) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The nodes whose port leads into a node, in edge order.
     *
     * @param  string $graphId
     * @param  string $nodeId
     * @param  string $port
     * @return string[]
     */
    public function sources($graphId, $nodeId, $port)
    {
        $sources = [];
        foreach ($this->graph->edges($graphId) as $edge) {
            if ($edge['toNodeId'] === $nodeId && $edge['fromPort'] === $port) {
                $sources[] = $edge['fromNodeId'];
            }
        }

        return $sources;
    }

    /**
     * One node of a workflow.
     *
     * @param  string $graphId
     * @param  string $nodeId
     * @return array|null Null when the node is not in the workflow.
     */
    public function node($graphId, $nodeId)
    {
        list($nodes) = $this->graphOf($graphId);

        return isset($nodes[$nodeId]) ? $nodes[$nodeId] : null;
    }

    /**
     * The graph's nodes by id and the nodes each port leads to.
     *
     * @param  string $graphId
     * @return array [nodes, next]
     */
    private function graphOf($graphId)
    {
        $nodes = [];
        foreach ($this->graph->nodes($graphId) as $node) {
            $nodes[$node['id']] = $node;
        }
        $next = [];
        foreach ($this->graph->edges($graphId) as $edge) {
            $next[$edge['fromNodeId']][$edge['fromPort']][] = $edge['toNodeId'];
        }

        return [$nodes, $next];
    }
}
