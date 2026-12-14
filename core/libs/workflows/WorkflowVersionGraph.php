<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\MVC\Models\Workflowversion;

/**
 * Reads the graph a published Workflowversion stores (WorkflowSnapshot's shape), the graph runs execute from
 * (PP-015): a run pinned to a version takes every step from that version, whatever the draft or a later version
 * looks like. A version is immutable, so the graphs read are kept for the next step of the same worker.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowVersionGraph implements WorkflowGraphSource
{
    /**
     * The most version graphs kept in memory; the oldest read is dropped first.
     */
    private const KEPT = 32;

    /**
     * @var array Graphs by version id: ['nodes' => [...], 'edges' => [...]]
     */
    private $graphs = [];

    /**
     * The nodes of the version's snapshot; none when there is no such version.
     *
     * @param  string $versionId
     * @return array[]
     */
    public function nodes($versionId)
    {
        return $this->graph((string) $versionId)['nodes'];
    }

    /**
     * The edges of the version's snapshot; none when there is no such version.
     *
     * @param  string $versionId
     * @return array[]
     */
    public function edges($versionId)
    {
        return $this->graph((string) $versionId)['edges'];
    }

    /**
     * The workflow's latest published version.
     *
     * @param  string $workflowId
     * @return array|null ['id', 'number']; null when the workflow has no version
     */
    public function latest($workflowId)
    {
        $version = Workflowversion::findFirst([
            'columns' => 'id, number',
            'conditions' => 'workflowId = :workflowId: AND deleted = false',
            'bind' => ['workflowId' => (string) $workflowId],
            'order' => 'number DESC',
        ]);

        return $version ? ['id' => (string) $version->id, 'number' => (int) $version->number] : null;
    }

    /**
     * The snapshot stored as JSON text, as nodes and edges in WorkflowGraphSource's shape.
     *
     * @param  mixed $json The `graph` column
     * @return array ['nodes' => [...], 'edges' => [...]]
     */
    public static function decode($json)
    {
        $graph = is_string($json) ? json_decode($json, true) : null;
        $graph = is_array($graph) ? $graph : [];
        $nodes = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (!is_array($node) || !isset($node['id'])) {
                continue;
            }
            $config = WorkflowGraphReader::decodeConfig($node['config'] ?? null);
            $nodes[] = [
                'id' => (string) $node['id'],
                'name' => isset($node['name']) ? (string) $node['name'] : null,
                'category' => (string) ($node['category'] ?? ''),
                'kind' => (string) ($node['kind'] ?? ''),
                'config' => is_array($config) ? $config : [],
                'positionX' => isset($node['positionX']) ? (int) $node['positionX'] : null,
                'positionY' => isset($node['positionY']) ? (int) $node['positionY'] : null,
            ];
        }
        $edges = [];
        foreach (is_array($graph['edges'] ?? null) ? $graph['edges'] : [] as $edge) {
            if (!is_array($edge) || !isset($edge['id'], $edge['fromNodeId'], $edge['toNodeId'])) {
                continue;
            }
            $edges[] = [
                'id' => (string) $edge['id'],
                'fromNodeId' => (string) $edge['fromNodeId'],
                'fromPort' => (string) ($edge['fromPort'] ?? ''),
                'toNodeId' => (string) $edge['toNodeId'],
            ];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * @param  string $versionId
     * @return array ['nodes' => [...], 'edges' => [...]]
     */
    private function graph(string $versionId): array
    {
        if (isset($this->graphs[$versionId])) {
            return $this->graphs[$versionId];
        }
        $version = $versionId === '' ? false : Workflowversion::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $versionId],
        ]);
        if (!$version) {
            // A missing version is not kept: the caller fails the run on its missing nodes.
            return ['nodes' => [], 'edges' => []];
        }
        if (count($this->graphs) >= self::KEPT) {
            array_shift($this->graphs);
        }

        return $this->graphs[$versionId] = self::decode($version->graph);
    }
}
