<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowVersionGraph;

/**
 * Published workflow versions held in memory, for tests whose workflows are stubs: `publish` stores a graph as a
 * workflow's next version, and runs read it back by the version's id as they read a Workflowversion's snapshot.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InMemoryWorkflowVersions extends WorkflowVersionGraph
{
    /**
     * @var array[] versionId => {workflowId, number, nodes, edges}
     */
    private $versions = [];

    /**
     * Store the graph as the workflow's next version.
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @param  array[] $edges
     * @return array ['id', 'number']
     */
    public function publish(string $workflowId, array $nodes, array $edges): array
    {
        $latest = $this->latest($workflowId);
        $number = $latest === null ? 1 : $latest['number'] + 1;
        $id = 'v' . $number . '-' . substr(md5($workflowId), 0, 12) . '-' . substr(md5(uniqid('', true)), 0, 8);
        $this->versions[$id] = ['workflowId' => $workflowId, 'number' => $number, 'nodes' => $nodes, 'edges' => $edges];

        return ['id' => $id, 'number' => $number];
    }

    /**
     * {@inheritdoc}
     */
    public function latest($workflowId)
    {
        $latest = null;
        foreach ($this->versions as $id => $version) {
            if ($version['workflowId'] === (string) $workflowId
                && ($latest === null || $version['number'] > $latest['number'])) {
                $latest = ['id' => $id, 'number' => $version['number']];
            }
        }

        return $latest;
    }

    /**
     * {@inheritdoc}
     */
    public function nodes($versionId)
    {
        return $this->versions[(string) $versionId]['nodes'] ?? [];
    }

    /**
     * {@inheritdoc}
     */
    public function edges($versionId)
    {
        return $this->versions[(string) $versionId]['edges'] ?? [];
    }
}
