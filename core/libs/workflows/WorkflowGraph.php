<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\OperationDescriptor;

/**
 * Checks the shape of a workflow's graph. Nodes are
 * `['id', 'category', 'kind', 'config' => array]` and edges
 * `['id', 'fromNodeId', 'fromPort', 'toNodeId']`.
 *
 * `edgeErrors` checks one edge as it is saved: both ends exist, the port is
 * one of the source node's (its error and compensate ports included), the port is free, the target is not the
 * trigger and the edge closes no cycle. `errors` checks a whole graph before it runs:
 * exactly one trigger, every edge valid, every port connected (a path ends
 * explicitly at an `end` node; error and compensate ports are optional), every other node reached, no cycles, and
 * compensation paths that hold only actions and are reached only from their compensate port (CompensationPaths).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowGraph
{
    /**
     * @var NodeKindCatalog
     */
    private $catalog;

    /**
     * @param NodeKindCatalog|null $catalog
     */
    public function __construct(?NodeKindCatalog $catalog = null)
    {
        $this->catalog = $catalog ?: new NodeKindCatalog();
    }

    /**
     * The problems that keep the graph from running, empty when it can run.
     *
     * @param  array $nodes
     * @param  array $edges
     * @return string[]
     */
    public function errors(array $nodes, array $edges)
    {
        $byId = $this->index($nodes);
        $errors = [];

        $triggers = $this->triggerCount($nodes);
        if ($triggers !== 1) {
            $errors[] = "A workflow needs exactly one trigger; it has {$triggers}.";
        }

        $edges = array_values($edges);
        foreach ($edges as $i => $edge) {
            $others = $edges;
            unset($others[$i]);
            foreach ($this->edgeShapeErrors($byId, $others, $edge) as $error) {
                $errors[] = $error;
            }
        }

        $used = [];
        $reached = [];
        foreach ($edges as $edge) {
            $used[$edge['fromNodeId']][$edge['fromPort']] = true;
            $reached[$edge['toNodeId']] = true;
        }
        foreach ($byId as $id => $node) {
            $name = $this->label($node);
            foreach ($this->ports($node) as $port) {
                if (!isset($used[$id][$port])) {
                    $errors[] = "Port '{$port}' of {$name} is not connected; connect it or end it with an end node.";
                }
            }
            if ($node['category'] !== NodeKindCatalog::TRIGGER && !isset($reached[$id])) {
                $errors[] = "{$name} is not reached from the trigger.";
            }
        }

        foreach ($this->joinErrors($byId, $edges) as $error) {
            $errors[] = $error;
        }

        foreach ((new CompensationPaths())->errors($byId, $edges, function (array $node) {
            return $this->label($node);
        }) as $error) {
            $errors[] = $error;
        }

        if ($this->hasCycle($edges)) {
            $errors[] = 'A workflow cannot loop back on itself.';
        } else {
            $label = function (array $node) {
                return $this->label($node);
            };
            foreach ((new ParallelBranches())->errors($byId, $edges, $label) as $error) {
                $errors[] = $error;
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * The problems with saving one edge next to the other edges of its
     * workflow (the edge itself left out), empty when it can be saved.
     *
     * @param  array $nodes
     * @param  array $otherEdges
     * @param  array $edge
     * @return string[]
     */
    public function edgeErrors(array $nodes, array $otherEdges, array $edge)
    {
        $errors = $this->edgeShapeErrors($this->index($nodes), $otherEdges, $edge);
        if ($errors === [] && $this->hasCycle(array_merge($otherEdges, [$edge]))) {
            $errors[] = 'This edge would make the workflow loop back on itself.';
        }

        return $errors;
    }

    /**
     * How many trigger nodes the graph has.
     *
     * @param  array $nodes
     * @return int
     */
    public function triggerCount(array $nodes)
    {
        return count(array_filter($nodes, function ($node) {
            return $node['category'] === NodeKindCatalog::TRIGGER;
        }));
    }

    /**
     * @param  array $byId
     * @param  array $otherEdges
     * @param  array $edge
     * @return string[]
     */
    private function edgeShapeErrors(array $byId, array $otherEdges, array $edge)
    {
        $from = isset($byId[$edge['fromNodeId']]) ? $byId[$edge['fromNodeId']] : null;
        $to = isset($byId[$edge['toNodeId']]) ? $byId[$edge['toNodeId']] : null;
        if ($from === null || $to === null) {
            return ['An edge must join two nodes of the same workflow.'];
        }
        if ($edge['fromNodeId'] === $edge['toNodeId']) {
            return ['An edge cannot join a node to itself.'];
        }

        $errors = [];
        $ports = array_merge(
            $this->ports($from),
            $this->errorPorts($from),
            $this->catalog->compensatePorts($from['category'], $from['kind'])
        );
        if (!in_array($edge['fromPort'], $ports, true) && !$this->isOutcomePort($from, $edge['fromPort'])) {
            $errors[] = "'{$edge['fromPort']}' is not a port of {$this->label($from)}"
                . ($ports === [] ? '; it has none.' : ' (' . implode(', ', $ports) . ').');
        }
        // Only a parallel split fans out: its port leads to each of its branches once.
        $fansOut = NodeKindCatalog::fansOut($from['category'], $from['kind']);
        foreach ($otherEdges as $other) {
            if ($other['fromNodeId'] !== $edge['fromNodeId'] || $other['fromPort'] !== $edge['fromPort']) {
                continue;
            }
            if (!$fansOut) {
                $errors[] = "Port '{$edge['fromPort']}' of {$this->label($from)} is already connected.";
                break;
            }
            if ($other['toNodeId'] === $edge['toNodeId']) {
                $errors[] = "Port '{$edge['fromPort']}' of {$this->label($from)} already leads to {$this->label($to)}.";
                break;
            }
        }
        if ($to['category'] === NodeKindCatalog::TRIGGER) {
            $errors[] = 'An edge cannot lead into the trigger.';
        }

        return $errors;
    }

    /**
     * The problems with the splits and joins: a split leads into two branches or more (none is the unconnected
     * port error), a join brings two branches or more together and waits for no more branches than lead into it.
     *
     * @param  array $byId
     * @param  array $edges
     * @return string[]
     */
    private function joinErrors(array $byId, array $edges)
    {
        $incoming = [];
        $outgoing = [];
        foreach ($edges as $edge) {
            $incoming[$edge['toNodeId']] = (isset($incoming[$edge['toNodeId']]) ? $incoming[$edge['toNodeId']] : 0) + 1;
            $outgoing[$edge['fromNodeId']][$edge['toNodeId']] = true;
        }
        $errors = [];
        foreach ($byId as $id => $node) {
            if (NodeKindCatalog::fansOut($node['category'], $node['kind'])) {
                $branches = isset($outgoing[$id]) ? count($outgoing[$id]) : 0;
                if ($branches === 1) {
                    $errors[] = "{$this->label($node)} splits into 1 branch; a split needs two or more.";
                }
                continue;
            }
            if (!NodeKindCatalog::joins($node['category'], $node['kind'])) {
                continue;
            }
            $count = isset($incoming[$id]) ? $incoming[$id] : 0;
            $config = is_array($node['config']) ? $node['config'] : [];
            $needed = JoinMode::needed($config, $count);
            if ($count < 2) {
                $errors[] = "{$this->label($node)} joins {$count} branch(es); a join needs two or more.";
            } elseif ($needed > $count) {
                $errors[] = "{$this->label($node)} waits for {$needed} branches but only {$count} lead into it.";
            }
        }

        return $errors;
    }

    /**
     * Whether the edges contain a directed cycle (depth-first search).
     *
     * @param  array $edges
     * @return bool
     */
    private function hasCycle(array $edges)
    {
        $next = [];
        foreach ($edges as $edge) {
            $next[$edge['fromNodeId']][] = $edge['toNodeId'];
        }

        $state = [];
        $visit = function ($id) use (&$visit, &$state, $next) {
            $state[$id] = 'open';
            foreach (isset($next[$id]) ? $next[$id] : [] as $to) {
                $seen = isset($state[$to]) ? $state[$to] : null;
                if ($seen === 'open' || ($seen === null && $visit($to))) {
                    return true;
                }
            }
            $state[$id] = 'done';
            return false;
        };

        foreach (array_keys($next) as $id) {
            if (!isset($state[$id]) && $visit($id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array $node
     * @return string[]
     */
    private function ports(array $node)
    {
        if (!$this->catalog->has($node['category'], $node['kind'])) {
            return [];
        }

        return $this->catalog->ports($node['category'], $node['kind'], $node['config']);
    }

    /**
     * Whether the port names a business outcome of a connector_action's operation (Workflows D-015): any outcome name
     * is accepted here, and publish checks it against the operation (ConnectorActionTargets).
     *
     * @param  array  $node
     * @param  mixed  $port
     * @return bool
     */
    private function isOutcomePort(array $node, $port)
    {
        return NodeKindCatalog::hasOutcomePorts($node['category'], $node['kind'])
            && is_string($port)
            && (bool) preg_match(OperationDescriptor::NAME_PATTERN, $port);
    }

    /**
     * The node's optional error ports.
     *
     * @param  array $node
     * @return string[]
     */
    private function errorPorts(array $node)
    {
        return $this->catalog->errorPorts($node['category'], $node['kind']);
    }

    /**
     * @param  array $nodes
     * @return array
     */
    private function index(array $nodes)
    {
        $byId = [];
        foreach ($nodes as $node) {
            $byId[$node['id']] = $node;
        }

        return $byId;
    }

    /**
     * @param  array $node
     * @return string
     */
    private function label(array $node)
    {
        $name = isset($node['name']) && $node['name'] !== null && $node['name'] !== '' ? $node['name'] : $node['kind'];
        return "node '{$name}'";
    }
}
