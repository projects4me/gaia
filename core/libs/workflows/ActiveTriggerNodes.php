<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\MVC\Models\Workflowversion;
use Phalcon\Db\Enum;

/**
 * Reads the trigger nodes of Active workflows: for a trigger kind, each node of that kind in the workflow's latest
 * published version (PP-015), with its config, the version it belongs to and its workflow's scope. A run started
 * from one of them is pinned to that version; the draft's trigger nodes start nothing until they are published.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ActiveTriggerNodes
{
    /**
     * The trigger nodes of this kind in Active workflows' latest versions.
     *
     * @param  string      $kind       A trigger kind, e.g. `issue.created` or `schedule`.
     * @param  string|null $workflowId  Only this workflow's nodes; every Active workflow's when null
     * @param  string|null $workspaceId Only the nodes of this workspace's workflows; every workspace's when null
     * @return array[] Each: workflowId, nodeId, config (array), scope (project ids), workspaceId, versionId,
     *                 versionNumber.
     */
    public function ofKind($kind, ?string $workflowId = null, ?string $workspaceId = null)
    {
        $nodes = [];
        foreach ($this->latestVersions($workflowId, $workspaceId) as $row) {
            $graph = WorkflowVersionGraph::decode($row['graph']);
            foreach ($graph['nodes'] as $node) {
                if ($node['category'] !== NodeKindCatalog::TRIGGER || $node['kind'] !== (string) $kind) {
                    continue;
                }
                $nodes[] = [
                    'workflowId' => (string) $row['workflowId'],
                    'nodeId' => $node['id'],
                    'config' => $node['config'],
                    'scope' => WorkflowScope::decode($row['scope']),
                    'workspaceId' => $row['workspaceId'] === null ? null : (string) $row['workspaceId'],
                    'versionId' => (string) $row['versionId'],
                    'versionNumber' => (int) $row['versionNumber'],
                ];
            }
        }

        return $nodes;
    }

    /**
     * The latest version of each Active workflow (or of the one asked for, or of one workspace's), with the
     * workflow's scope and workspace.
     *
     * @param  string|null $workflowId
     * @param  string|null $workspaceId
     * @return array[] versionId, versionNumber, graph, workflowId, scope, workspaceId
     */
    protected function latestVersions(?string $workflowId, ?string $workspaceId = null): array
    {
        $bind = [WorkflowStatus::ACTIVE];
        $only = '';
        if ($workflowId !== null) {
            $only = ' AND w.id = ?';
            $bind[] = $workflowId;
        }
        if ($workspaceId !== null) {
            $only .= ' AND w."workspaceId" = ?';
            $bind[] = $workspaceId;
        }

        return (new Workflowversion())->getReadConnection()->fetchAll(
            'SELECT DISTINCT ON (v."workflowId") v.id AS "versionId", v.number AS "versionNumber", v.graph,'
            . ' w.id AS "workflowId", w.scope, w."workspaceId"'
            . ' FROM workflow_versions v JOIN workflows w ON w.id = v."workflowId"'
            . ' WHERE v.deleted = false AND w.deleted = false AND w.status = ?' . $only
            . ' ORDER BY v."workflowId", v.number DESC',
            Enum::FETCH_ASSOC,
            $bind
        );
    }
}
