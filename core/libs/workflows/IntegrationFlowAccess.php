<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Exception\Access;
use Gaia\MVC\Models\Workflow;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;

/**
 * Writing an integration flow, or a node or edge of one, needs
 * `workspace.update` on top of the workflow action (Workflows D-005), the
 * grant every workspace environment resource uses (Workspaces D-003).
 * Business workflows keep their own rules. Outside a request (no ACL loaded:
 * CLI, the system) the check is skipped.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationFlowAccess
{
    public const NOT_ALLOWED = 'Only a workspace admin may change integration flows.';

    /**
     * Throw unless the caller may write a workflow of this kind.
     *
     * @param  mixed $kind
     * @return void
     * @throws Access
     */
    public function authorizeKind($kind)
    {
        if (WorkflowKind::isIntegrationFlow($kind) && !$this->mayUpdateWorkspaces()) {
            throw new Access(self::NOT_ALLOWED);
        }
    }

    /**
     * Throw unless the caller may write the graph of this workflow. An unknown
     * workflow passes: the graph rules refuse it with their own message.
     *
     * @param  string $workflowId
     * @return void
     * @throws Access
     */
    public function authorizeWorkflow($workflowId)
    {
        $this->authorizeKind($this->kindOf((string) $workflowId));
    }

    /**
     * The stored kind of the workflow, deleted or not, or null.
     *
     * @param  string $workflowId
     * @return string|null
     */
    protected function kindOf($workflowId)
    {
        if ($workflowId === '') {
            return null;
        }
        $workflow = Workflow::findFirst([
            'conditions' => 'id = :id:',
            'bind' => ['id' => $workflowId],
        ]);

        return $workflow ? (string) $workflow->kind : null;
    }

    /**
     * Whether the request's ACL allows `workspace.update`.
     *
     * @return bool
     */
    protected function mayUpdateWorkspaces()
    {
        return WorkspaceAdmin::isCaller();
    }
}
