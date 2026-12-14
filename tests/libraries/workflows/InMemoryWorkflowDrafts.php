<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowGraphReader;

/**
 * Workflows and their drafts held in memory, for tests whose workflows are stubs: `put` stores a workflow with its
 * draft's nodes and edges (edges given as [from, port, to]), and they are read back as WorkflowGraphReader reads them.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InMemoryWorkflowDrafts extends WorkflowGraphReader
{
    /**
     * @var array workflowId => {workflow, nodes, edges}
     */
    private $workflows = [];

    /**
     * Store a workflow and its draft.
     *
     * @param  string  $id
     * @param  array[] $nodes
     * @param  array[] $edges  [from, port, to] each.
     * @param  string  $status
     * @param  array   $scope  The project ids the workflow covers.
     * @return void
     */
    public function put(string $id, array $nodes, array $edges, string $status = 'Draft', array $scope = ['project-1'])
    {
        $this->workflows[$id] = [
            'workflow' => [
                'id' => $id, 'name' => 'Workflow ' . $id, 'status' => $status, 'version' => 1,
                'ownerId' => 'user-owner', 'createdUser' => 'user-creator', 'scope' => $scope,
            ],
            'nodes' => $nodes,
            'edges' => array_map([self::class, 'edge'], $edges),
        ];
    }

    /**
     * An edge from [from, port, to].
     *
     * @param  array $edge
     * @return array
     */
    public static function edge(array $edge)
    {
        return ['id' => implode('-', $edge), 'fromNodeId' => $edge[0], 'fromPort' => $edge[1], 'toNodeId' => $edge[2]];
    }

    /**
     * A node.
     *
     * @param  string $id
     * @param  string $category
     * @param  string $kind
     * @param  array  $config
     * @return array
     */
    public static function node($id, $category, $kind, array $config = [])
    {
        return [
            'id' => $id, 'name' => $id, 'category' => $category, 'kind' => $kind, 'config' => $config,
            'positionX' => 0, 'positionY' => 0,
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function workflow($workflowId)
    {
        return $this->workflows[$workflowId]['workflow'] ?? null;
    }

    /**
     * {@inheritdoc}
     */
    public function nodes($workflowId)
    {
        return $this->workflows[$workflowId]['nodes'] ?? [];
    }

    /**
     * {@inheritdoc}
     */
    public function edges($workflowId)
    {
        return $this->workflows[$workflowId]['edges'] ?? [];
    }
}
