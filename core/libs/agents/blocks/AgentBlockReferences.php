<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\MVC\Models\Agentblock;
use Gaia\MVC\Models\Issue;
use Phalcon\Db\Column;
use Phalcon\Db\Enum;

/**
 * The records an agent block or event points at (Agent runtime D-001): the issue (and so its project), the issues
 * that block it or resolved it, and, for an event, its block.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockReferences
{
    /**
     * The project of a live issue, or null when there is no such issue.
     *
     * @param  string $issueId
     * @return string|null
     */
    public function projectOfIssue(string $issueId): ?string
    {
        if ($issueId === '') {
            return null;
        }
        $issue = Issue::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => $issueId],
        ]);

        return $issue ? (string) $issue->projectId : null;
    }

    /**
     * Whether a live block with the id is on the issue.
     *
     * @param  string $blockId
     * @param  string $issueId
     * @return bool
     */
    public function isBlockOfIssue(string $blockId, string $issueId): bool
    {
        if ($blockId === '' || $issueId === '') {
            return false;
        }

        return (bool) Agentblock::findFirst([
            'conditions' => 'id = :id: AND issueId = :issueId: AND deleted = false',
            'bind' => ['id' => $blockId, 'issueId' => $issueId],
        ]);
    }

    /**
     * The stored values of a live block, read with a row lock (SELECT ... FOR UPDATE) so a change in the caller's
     * transaction checks against what no other request can move until it commits; null when there is no such block.
     *
     * @param  string $blockId
     * @return array|null
     */
    public function lockedState(string $blockId): ?array
    {
        if ($blockId === '') {
            return null;
        }
        (new Agentblock())->getWriteConnection()->fetchOne(
            'SELECT "id" FROM agent_blocks WHERE "id" = ? FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$blockId],
            [Column::BIND_PARAM_STR]
        );
        $block = Agentblock::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $blockId],
        ]);

        return $block ? $block->toArray() : null;
    }
}
