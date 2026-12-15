<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workspaces;

use Gaia\Exception\Access;
use Gaia\MVC\Models\Workspace;

/**
 * Who may create an agent in a workspace (Workspaces D-006). A new agent
 * joins every live project of its workspace, so the caller must be a
 * workspace admin (`workspace.update`) or a member of one of those projects;
 * a workspace without live projects therefore takes agents from admins only.
 * A missing or unknown workspace is left to the agent's own validation (422).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workspaces
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkspaceAgentAccess
{
    const NOT_IN_WORKSPACE = 'Only a workspace admin or a member of the workspace can create an agent in it.';

    /**
     * @var WorkspaceMemberships
     */
    protected $memberships;

    /**
     * @param WorkspaceMemberships|null $memberships
     */
    public function __construct($memberships = null)
    {
        $this->memberships = $memberships ?: new WorkspaceMemberships();
    }

    /**
     * @param  string|null $callerId    The user the request acts as
     * @param  mixed       $workspaceId The workspace of the new agent
     * @return void
     * @throws Access The caller may not add agents to the workspace
     */
    public function assertMayCreate($callerId, $workspaceId)
    {
        if (!is_string($workspaceId) || $workspaceId === '' || $this->callerIsWorkspaceAdmin()) {
            return;
        }
        if (!$this->workspaceExists($workspaceId)) {
            return;
        }

        $projectIds = $this->memberships->projectIds($workspaceId);
        if ($callerId !== null && $callerId !== '' && !empty($projectIds)
            && !empty($this->memberships->projectIdsOfMember((string) $callerId, $projectIds))
        ) {
            return;
        }

        throw new Access(self::NOT_IN_WORKSPACE);
    }

    /**
     * @return bool
     */
    protected function callerIsWorkspaceAdmin()
    {
        return WorkspaceAdmin::isCaller();
    }

    /**
     * @param  string $workspaceId
     * @return bool
     */
    protected function workspaceExists($workspaceId)
    {
        return (bool) Workspace::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $workspaceId],
        ]);
    }
}
