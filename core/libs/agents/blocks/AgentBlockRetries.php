<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentblock;
use Gaia\MVC\Models\Agentevent;
use Gaia\MVC\Models\Issue;
use Gaia\MVC\Models\Issuestatus;
use Gaia\MVC\Models\Repository;
use Gaia\MVC\Models\Workspace;

/**
 * Reads what retrying an agent block needs (Agent runtime D-004): the block under lock, the retries made on its issue
 * for its signature, its issue, its agent and the runtime that serves it, the repositories of the issue's project, and
 * the blocks and events of the retry history.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockRetries
{
    /**
     * A live block, its row locked for the caller's transaction; null when there is none.
     *
     * @param  string $blockId
     * @return Agentblock|null
     */
    public function lockedBlock(string $blockId): ?Agentblock
    {
        if ((new AgentBlockReferences())->lockedState($blockId) === null) {
            return null;
        }

        return Agentblock::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $blockId],
        ]) ?: null;
    }

    /**
     * The retries made on the issue for the signature, over all its blocks.
     *
     * @param  string $issueId
     * @param  string $signatureHash
     * @return int
     */
    public function retriesOf(string $issueId, string $signatureHash): int
    {
        return (int) Agentblock::sum([
            'column' => 'retryCount',
            'conditions' => 'issueId = :issueId: AND signatureHash = :hash: AND deleted = false',
            'bind' => ['issueId' => $issueId, 'hash' => $signatureHash],
        ]);
    }

    /**
     * @param  string $issueId
     * @return Issue|null the live issue
     */
    public function issue(string $issueId): ?Issue
    {
        // issues.deleted is a smallint column (see AgentBlockReferences).
        return Issue::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => $issueId],
        ]) ?: null;
    }

    /**
     * The issue status with the name: the project's own, else the system one (the system statuses belong to no project).
     *
     * @param  string $projectId
     * @param  string $name
     * @return array|null id and name
     */
    public function issueStatus(string $projectId, string $name): ?array
    {
        // issue_statuses.deleted is a smallint column.
        $conditions = 'name = :name: AND deleted = 0 AND ';
        $row = Issuestatus::findFirst([
            'conditions' => $conditions . 'projectId = :projectId:',
            'bind' => ['name' => $name, 'projectId' => $projectId],
        ]) ?: Issuestatus::findFirst([
            'conditions' => $conditions . "(projectId IS NULL OR projectId = '')",
            'bind' => ['name' => $name],
        ]);

        return $row ? ['id' => (string) $row->id, 'name' => (string) $row->name] : null;
    }

    /**
     * @param  string $agentId
     * @return Agent|null the live agent
     */
    public function agent(string $agentId): ?Agent
    {
        return Agent::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $agentId],
        ]) ?: null;
    }

    /**
     * The runtime that serves the agent: its own, else its workspace's (Rbac D-073, D-080).
     *
     * @param  Agent $agent
     * @return string the Serviceclient record id; empty when none serves it
     */
    public function runtimeOf(Agent $agent): string
    {
        $own = (string) ($agent->runtimeId ?? '');
        if ($own !== '' || (string) ($agent->workspaceId ?? '') === '') {
            return $own;
        }
        $workspace = Workspace::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => (string) $agent->workspaceId],
        ]);

        return $workspace ? (string) ($workspace->runtimeId ?? '') : '';
    }

    /**
     * The names of the repositories of the project, whose running suites keep its runtime from being calm.
     *
     * @param  string $projectId
     * @return string[]
     */
    public function repositoriesOf(string $projectId): array
    {
        $names = [];
        $rows = Repository::find([
            'conditions' => 'projectId = :projectId: AND deleted = false',
            'bind' => ['projectId' => $projectId],
        ]);
        foreach ($rows as $row) {
            $names[] = (string) $row->name;
        }

        return $names;
    }

    /**
     * The retry history of the block's issue and signature: each block (oldest first) with its events.
     *
     * @param  Agentblock $block
     * @return array[] each: block (class, signature, status, resolution, retryCount, firstBlockedAt) and events
     *                 (at, kind, note), oldest first
     */
    public function history(Agentblock $block): array
    {
        $history = [];
        $blocks = Agentblock::find([
            'conditions' => 'issueId = :issueId: AND signatureHash = :hash: AND deleted = false',
            'bind' => ['issueId' => (string) $block->issueId, 'hash' => (string) $block->signatureHash],
            'order' => 'firstBlockedAt ASC',
        ]);
        foreach ($blocks as $row) {
            $events = Agentevent::find([
                'conditions' => 'blockId = :blockId: AND deleted = false',
                'bind' => ['blockId' => (string) $row->id],
                'order' => 'at ASC',
            ]);
            $history[] = [
                'block' => [
                    'class' => (string) $row->class,
                    'signature' => (string) $row->signature,
                    'status' => (string) $row->status,
                    'resolution' => $row->resolution,
                    'retryCount' => (int) $row->retryCount,
                    'firstBlockedAt' => (string) $row->firstBlockedAt,
                ],
                'events' => array_map(function ($event) {
                    return ['at' => (string) $event->at, 'kind' => (string) $event->kind, 'note' => $event->note];
                }, iterator_to_array($events)),
            ];
        }

        return $history;
    }

    /**
     * The agent's blocks of the issue that are being retried (retry_due or retrying).
     *
     * @param  string $issueId
     * @param  string $agentId
     * @return Agentblock[]
     */
    public function retryingBlocks(string $issueId, string $agentId): array
    {
        $rows = Agentblock::find([
            'conditions' => 'issueId = :issueId: AND agentId = :agentId: AND status IN ({statuses:array}) AND deleted = false',
            'bind' => ['issueId' => $issueId, 'agentId' => $agentId, 'statuses' => V::RETRY_STATUSES],
        ]);

        return iterator_to_array($rows);
    }
}
