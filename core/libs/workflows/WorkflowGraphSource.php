<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Where a walk reads a workflow graph's nodes and edges (PP-015). Runs read the snapshot of the Workflowversion they
 * are pinned to (WorkflowVersionGraph, the graph id is the version's id); the editor, test runs and reference sync
 * read the live draft (WorkflowGraphReader, the graph id is the workflow's id).
 *
 * Nodes come in the shape `{id, name, category, kind, config (array), positionX, positionY}`, edges in the shape
 * `{id, fromNodeId, fromPort, toNodeId}`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface WorkflowGraphSource
{
    /**
     * The graph's nodes; none when there is no such graph.
     *
     * @param  string $graphId
     * @return array[]
     */
    public function nodes($graphId);

    /**
     * The graph's edges; none when there is no such graph.
     *
     * @param  string $graphId
     * @return array[]
     */
    public function edges($graphId);
}
