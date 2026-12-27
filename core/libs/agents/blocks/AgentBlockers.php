<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Issues\IssueDoneStatuses;
use Gaia\MVC\Models\Agentblock;
use Gaia\MVC\Models\Issue;
use Gaia\MVC\Models\Issuetype;
use Phalcon\Db\Column;

/**
 * Reads the agent blocks and issues behind blocker issues (Agent runtime D-005): the blocks of a signature that may
 * share one, the open issue already recorded as its blocker, and the blocks that wait for a blocker issue. A
 * signature is grouped per project: blocks of other projects, and blocker issues outside the project, are never
 * seen, so one project's blocker never lists or links another's issues. All queries use bound parameters and see
 * only live rows.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockers
{
    /**
     * The statuses of a block that waits for its blocker issue: it is released when the blocker is done.
     */
    public const WAITING_STATUSES = [V::STATUS_OPEN, V::STATUS_ESCALATED];

    private IssueDoneStatuses $done;

    /**
     * @param IssueDoneStatuses|null $done
     */
    public function __construct(?IssueDoneStatuses $done = null)
    {
        $this->done = $done ?? new IssueDoneStatuses();
    }

    /**
     * Takes the signature's transaction lock in the project, so two reports of one signature at once group one after
     * the other and create one blocker issue, not two.
     *
     * @param  string $projectId
     * @param  string $signatureHash
     * @return void
     */
    public function lockSignature(string $projectId, string $signatureHash): void
    {
        (new Agentblock())->getWriteConnection()->execute(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['agent-blocker:' . $projectId . ':' . $signatureHash],
            [Column::BIND_PARAM_STR]
        );
    }

    /**
     * The signature's unresolved blocks in the project reported (first or again) at or after the time.
     *
     * @param  string $projectId
     * @param  string $signatureHash
     * @param  string $since UTC date and time
     * @return Agentblock[]
     */
    public function candidates(string $projectId, string $signatureHash, string $since): array
    {
        $rows = Agentblock::find([
            'conditions' => 'projectId = :projectId: AND signatureHash = :hash: AND status <> :resolved: '
                . 'AND lastBlockedAt >= :since: AND deleted = false',
            'bind' => [
                'projectId' => $projectId,
                'hash' => $signatureHash,
                'resolved' => V::STATUS_RESOLVED,
                'since' => $since,
            ],
            'order' => 'firstBlockedAt ASC',
        ]);

        return iterator_to_array($rows);
    }

    /**
     * The open issue recorded as the signature's blocker in the project: the blocker of its most recently reported
     * block whose blocker issue is live, not done and in the project (a blockerIssueId a runtime reported from
     * another project is never shared).
     *
     * @param  string $projectId
     * @param  string $signatureHash
     * @return string|null
     */
    public function recordedBlocker(string $projectId, string $signatureHash): ?string
    {
        $rows = Agentblock::find([
            'conditions' => "projectId = :projectId: AND signatureHash = :hash: AND blockerIssueId IS NOT NULL "
                . "AND blockerIssueId <> '' AND deleted = false",
            'bind' => ['projectId' => $projectId, 'hash' => $signatureHash],
            'columns' => 'blockerIssueId',
            'order' => 'lastBlockedAt DESC',
        ]);
        $seen = [];
        foreach ($rows as $row) {
            $issueId = (string) $row->blockerIssueId;
            if (isset($seen[$issueId])) {
                continue;
            }
            $seen[$issueId] = true;
            if ($this->isOpenBlocker($issueId, $projectId)) {
                return $issueId;
            }
        }

        return null;
    }

    /**
     * Whether the issue is live and not done (and, when a project is given, in that project), so a block it blocks
     * waits for it.
     *
     * @param  string|null $issueId
     * @param  string|null $projectId null: any project
     * @return bool
     */
    public function isOpenBlocker(?string $issueId, ?string $projectId = null): bool
    {
        $issueId = (string) $issueId;
        if ($issueId === '') {
            return false;
        }
        // issues.deleted is a smallint column.
        $issue = Issue::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => $issueId],
        ]);
        if (!$issue || ($projectId !== null && (string) $issue->projectId !== $projectId)) {
            return false;
        }

        return !$this->done->isDone($issue);
    }

    /**
     * Locks the blocker issue's row (shared) until the transaction ends and checks it is still open, so it cannot be
     * moved to done, and its release job run, while blocks join it: a block never joins a blocker whose release
     * has already passed it by.
     *
     * @param  string $issueId
     * @param  string $projectId
     * @return bool
     */
    public function lockOpenBlocker(string $issueId, string $projectId): bool
    {
        (new Issue())->getWriteConnection()->query(
            'SELECT 1 FROM issues WHERE id = ? FOR SHARE',
            [$issueId],
            [Column::BIND_PARAM_STR]
        );

        return $this->isOpenBlocker($issueId, $projectId);
    }

    /**
     * The blocks that wait for the blocker issue (open or escalated).
     *
     * @param  string $blockerIssueId
     * @return Agentblock[]
     */
    public function waitingBlocks(string $blockerIssueId): array
    {
        $rows = Agentblock::find([
            'conditions' => 'blockerIssueId = :blocker: AND status IN ({statuses:array}) AND deleted = false',
            'bind' => ['blocker' => $blockerIssueId, 'statuses' => self::WAITING_STATUSES],
            'order' => 'firstBlockedAt ASC',
        ]);

        return iterator_to_array($rows);
    }

    /**
     * @param  string $blockerIssueId
     * @return bool Whether any block waits for the issue.
     */
    public function hasWaitingBlocks(string $blockerIssueId): bool
    {
        if ($blockerIssueId === '') {
            return false;
        }

        return Agentblock::count([
            'conditions' => 'blockerIssueId = :blocker: AND status IN ({statuses:array}) AND deleted = false',
            'bind' => ['blocker' => $blockerIssueId, 'statuses' => self::WAITING_STATUSES],
        ]) > 0;
    }

    /**
     * The Bug issue type of the project: its own, else a system one (system types belong to no project).
     *
     * @param  string $projectId
     * @return string|null
     */
    public function bugType(string $projectId): ?string
    {
        // issue_types.deleted is a smallint column.
        $type = Issuetype::findFirst([
            'conditions' => "name = 'Bug' AND projectId = :projectId: AND deleted = 0",
            'bind' => ['projectId' => $projectId],
        ]) ?: Issuetype::findFirst([
            'conditions' => "name = 'Bug' AND (projectId IS NULL OR projectId = '') AND deleted = 0",
            'order' => 'system DESC, id ASC',
        ]);

        return $type ? (string) $type->id : null;
    }
}
