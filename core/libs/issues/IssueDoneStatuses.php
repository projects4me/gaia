<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Issues;

use Gaia\MVC\Models\Issue;
use Gaia\MVC\Models\Issuestatus;

/**
 * Tells whether an issue is in a done status: one whose `done` flag is set. The status is the issue's statusId, else
 * the status named like its status in its project, else the system one of that name (system statuses belong to no
 * project).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Issues
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueDoneStatuses
{
    /**
     * @param  Issue $issue
     * @return bool
     */
    public function isDone(Issue $issue): bool
    {
        return $this->isDoneStatus(
            (string) ($issue->projectId ?? ''),
            (string) ($issue->statusId ?? ''),
            (string) ($issue->status ?? '')
        );
    }

    /**
     * Whether the live issue with the id is in a done status; false when there is no such issue.
     *
     * @param  string $issueId
     * @return bool
     */
    public function isIssueDone(string $issueId): bool
    {
        if ($issueId === '') {
            return false;
        }
        // issues.deleted is a smallint column.
        $issue = Issue::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => $issueId],
        ]);

        return $issue ? $this->isDone($issue) : false;
    }

    /**
     * @param  string $projectId
     * @param  string $statusId
     * @param  string $statusName
     * @return bool
     */
    public function isDoneStatus(string $projectId, string $statusId, string $statusName): bool
    {
        // issue_statuses.deleted is a smallint column.
        if ($statusId !== '') {
            $status = Issuestatus::findFirst([
                'conditions' => 'id = :id: AND deleted = 0',
                'bind' => ['id' => $statusId],
            ]);
            if ($status) {
                return (int) $status->done === 1;
            }
        }
        if ($statusName === '') {
            return false;
        }
        $status = Issuestatus::findFirst([
            'conditions' => 'name = :name: AND projectId = :projectId: AND deleted = 0',
            'bind' => ['name' => $statusName, 'projectId' => $projectId],
        ]) ?: Issuestatus::findFirst([
            'conditions' => "name = :name: AND (projectId IS NULL OR projectId = '') AND deleted = 0",
            'bind' => ['name' => $statusName],
        ]);

        return $status ? (int) $status->done === 1 : false;
    }
}
