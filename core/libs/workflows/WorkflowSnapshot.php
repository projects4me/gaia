<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Turns a workflow's nodes and edges into the graph a Workflowversion stores (PP-015), and gives that graph its JSON
 * text and its hash. The shape is a contract Prometheus reads: `{"nodes":[{"id","category","kind","name","config",
 * "positionX","positionY"}],"edges":[{"id","fromNodeId","fromPort","toNodeId"}]}`, nodes and edges ordered by id,
 * config as an object. The hash is the SHA-256 of the JSON without the canvas positions and with every object's keys
 * sorted, so the same graph always hashes the same, whatever order its rows or config keys were read in, and moving a
 * node (allowed while a workflow is active) is not a change to publish.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowSnapshot
{
    /**
     * The snapshot of these nodes and edges (as `WorkflowGraphReader` reads them).
     *
     * @param  array $nodes
     * @param  array $edges
     * @return array ['nodes' => [...], 'edges' => [...]]
     */
    public function build(array $nodes, array $edges): array
    {
        $snapshotNodes = [];
        foreach ($nodes as $node) {
            $config = WorkflowGraphReader::decodeConfig($node['config'] ?? null);
            $snapshotNodes[] = [
                'id' => (string) $node['id'],
                'category' => (string) ($node['category'] ?? ''),
                'kind' => (string) ($node['kind'] ?? ''),
                'name' => isset($node['name']) ? (string) $node['name'] : null,
                'config' => is_array($config) ? $config : [],
                'positionX' => self::position($node['positionX'] ?? null),
                'positionY' => self::position($node['positionY'] ?? null),
            ];
        }
        $snapshotEdges = [];
        foreach ($edges as $edge) {
            $snapshotEdges[] = [
                'id' => (string) $edge['id'],
                'fromNodeId' => (string) $edge['fromNodeId'],
                'fromPort' => (string) $edge['fromPort'],
                'toNodeId' => (string) $edge['toNodeId'],
            ];
        }

        return ['nodes' => self::byId($snapshotNodes), 'edges' => self::byId($snapshotEdges)];
    }

    /**
     * The snapshot as the JSON text stored in `Workflowversion.graph`.
     *
     * @param  array $snapshot
     * @return string
     */
    public function encode(array $snapshot): string
    {
        return $this->json($snapshot, false);
    }

    /**
     * The snapshot's hash, positions left out.
     *
     * @param  array $snapshot
     * @return string 64 hex characters
     */
    public function hash(array $snapshot): string
    {
        foreach ($snapshot['nodes'] ?? [] as $i => $node) {
            unset($snapshot['nodes'][$i]['positionX'], $snapshot['nodes'][$i]['positionY']);
        }

        return hash('sha256', $this->json($snapshot, true));
    }

    /**
     * @param  array $snapshot
     * @param  bool  $sortKeys
     * @return string
     */
    private function json(array $snapshot, bool $sortKeys): string
    {
        $nodes = [];
        foreach ($snapshot['nodes'] ?? [] as $node) {
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $node['config'] = self::objects($sortKeys ? self::sortKeys($config) : $config, true);
            $nodes[] = $node;
        }
        $data = ['nodes' => $nodes, 'edges' => array_values($snapshot['edges'] ?? [])];

        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * A value with its associative arrays as objects, so an empty config is `{}` and not `[]`.
     *
     * @param  mixed $value
     * @param  bool  $isObject Whether an empty array here is an object
     * @return mixed
     */
    private static function objects($value, bool $isObject = false)
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = $value !== [] && array_keys($value) === range(0, count($value) - 1);
        $mapped = [];
        foreach ($value as $key => $item) {
            $mapped[$key] = self::objects($item);
        }
        if ($isList || ($value === [] && !$isObject)) {
            return $mapped;
        }

        return (object) $mapped;
    }

    /**
     * @param  mixed $value
     * @return mixed The value with every associative array's keys sorted
     */
    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }
        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * @param  array $rows
     * @return array The rows ordered by id
     */
    private static function byId(array $rows): array
    {
        usort($rows, function ($a, $b) {
            return strcmp($a['id'], $b['id']);
        });

        return $rows;
    }

    /**
     * @param  mixed $value
     * @return int|null
     */
    private static function position($value)
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
