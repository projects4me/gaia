<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Issues;

use Gaia\MVC\Models\Issuestatus;
use Gaia\MVC\Models\Issuetype;
use Gaia\MVC\Models\Milestone;

/**
 * Finds the records an issue's lookup fields point at, within the issue's project: its statuses, types and
 * milestones. A status or type that belongs to no project (projectId NULL or '') is a global one that every project
 * can use. Only live (not deleted) records count. It is the one place these lookups live; IssueLookupRules and the
 * workflow steps both read through it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Issues
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueLookups
{
    /**
     * Global records have no project.
     */
    private const GLOBAL_SCOPE = "(projectId IS NULL OR projectId = '')";

    /**
     * The issue status with this id or name: the project's own status, else a global one.
     *
     * @param  string $projectId
     * @param  string $status An id or a name.
     * @return array|null {id, name}
     */
    public function status(string $projectId, string $status): ?array
    {
        // issue_statuses.deleted is a smallint column.
        $conditions = '(id = :status: OR name = :status:) AND deleted = 0 AND ';
        $row = Issuestatus::findFirst([
            'conditions' => $conditions . 'projectId = :projectId:',
            'bind' => ['projectId' => $projectId, 'status' => $status],
        ]) ?: Issuestatus::findFirst([
            'conditions' => $conditions . self::GLOBAL_SCOPE,
            'bind' => ['status' => $status],
        ]);

        return $row ? $this->statusRow($row) : null;
    }

    /**
     * The issue status with this id, when it is the project's own or a global one.
     *
     * @param  string $projectId
     * @param  string $statusId
     * @return array|null {id, name}
     */
    public function statusById(string $projectId, string $statusId): ?array
    {
        $row = Issuestatus::findFirst([
            'conditions' => 'id = :id: AND deleted = 0 AND (projectId = :projectId: OR ' . self::GLOBAL_SCOPE . ')',
            'bind' => ['id' => $statusId, 'projectId' => $projectId],
        ]);

        return $row ? $this->statusRow($row) : null;
    }

    /**
     * The status a new issue starts in: the project's first status by sortOrder, else the first global one.
     *
     * @param  string $projectId
     * @return array|null {id, name}
     */
    public function firstStatus(string $projectId): ?array
    {
        // Postgres sorts NULL sortOrders last on ASC.
        $order = 'sortOrder ASC, name ASC';
        $row = ($projectId === '' ? null : Issuestatus::findFirst([
            'conditions' => 'projectId = :projectId: AND deleted = 0',
            'bind' => ['projectId' => $projectId],
            'order' => $order,
        ])) ?: Issuestatus::findFirst([
            'conditions' => self::GLOBAL_SCOPE . ' AND deleted = 0',
            'order' => $order,
        ]);

        return $row ? $this->statusRow($row) : null;
    }

    /**
     * Whether a live issue type can be used in the project: one of the project's own or a global one.
     *
     * @param  string $typeId
     * @param  string $projectId
     * @return bool
     */
    public function typeInProject(string $typeId, string $projectId): bool
    {
        // issue_types.deleted is a smallint column.
        return (bool) Issuetype::findFirst([
            'conditions' => 'id = :id: AND deleted = 0 AND (projectId = :projectId: OR ' . self::GLOBAL_SCOPE . ')',
            'bind' => ['id' => $typeId, 'projectId' => $projectId],
        ]);
    }

    /**
     * Whether a live milestone belongs to the project. Milestones are never global.
     *
     * @param  string $milestoneId
     * @param  string $projectId
     * @return bool
     */
    public function milestoneInProject(string $milestoneId, string $projectId): bool
    {
        // milestones.deleted is a smallint column.
        return (bool) Milestone::findFirst([
            'conditions' => 'id = :id: AND deleted = 0 AND projectId = :projectId:',
            'bind' => ['id' => $milestoneId, 'projectId' => $projectId],
        ]);
    }

    /**
     * @param  Issuestatus $row
     * @return array {id, name}
     */
    private function statusRow($row): array
    {
        return ['id' => (string) $row->id, 'name' => (string) $row->name];
    }
}
