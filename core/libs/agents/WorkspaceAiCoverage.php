<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

use Gaia\Libraries\Workspaces\WorkspaceMemberships;
use Gaia\MVC\Models\Projectai;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Keeps the projects' AI settings (Projectai) in step with their workspace's
 * AI-for-all-projects agent (Docs D-019). Covering a project enables its row
 * with the agent as the acting agent: the row is created, taken over (its
 * limits stay) or, when it was deleted, brought back, since a project has one
 * row even among deleted ones. Withdrawing an agent disables the rows it acts
 * on; rows are never deleted. Every row is saved through the Projectai rules.
 *
 * The agent's own switch is strict: a row that cannot follow fails the
 * agent's save. For a project that joins or moves the result says why it
 * could not follow; the caller keeps that from undoing the project's write.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkspaceAiCoverage
{
    /**
     * @var WorkspaceMemberships
     */
    protected $memberships;

    /**
     * @var CoveringAgents
     */
    protected $agents;

    /**
     * @param WorkspaceMemberships|null $memberships
     * @param CoveringAgents|null       $agents
     */
    public function __construct($memberships = null, $agents = null)
    {
        $this->memberships = $memberships ?: new WorkspaceMemberships();
        $this->agents = $agents ?: new CoveringAgents();
    }

    /**
     * Cover every live project of the agent's workspace.
     *
     * @param  object $agent
     * @return void
     * @throws \RuntimeException When a project's AI settings could not be saved
     */
    public function apply($agent)
    {
        $workspaceId = (string) ($agent->workspaceId ?? '');
        if ($workspaceId === '') {
            return;
        }
        foreach ($this->memberships->projectIds($workspaceId) as $projectId) {
            $this->orThrow($this->cover($projectId, (string) $agent->id));
        }
    }

    /**
     * Disable every enabled row of a live project the agent is the acting agent of.
     *
     * @param  string $agentId
     * @return void
     * @throws \RuntimeException When a row could not be saved
     */
    public function withdraw($agentId)
    {
        foreach ($this->enabledRowsOf((string) $agentId) as $row) {
            $this->orThrow($this->disable($row));
        }
    }

    /**
     * Cover a project that joined the workspace, when it has a covering agent.
     *
     * @param  string      $projectId
     * @param  string|null $workspaceId
     * @return string|null Why the project could not be covered, null when it was or needed nothing
     */
    public function projectJoined($projectId, $workspaceId)
    {
        if ($this->isBlank($projectId) || $this->isBlank($workspaceId)) {
            return null;
        }
        return $this->coverJoined((string) $projectId, (string) $workspaceId);
    }

    /**
     * A project moved between workspaces: an acting agent outside the new
     * workspace stops acting on it, and the new workspace's covering agent
     * covers it.
     *
     * @param  string      $projectId
     * @param  string|null $fromWorkspaceId
     * @param  string      $toWorkspaceId
     * @return string|null Why the project could not be updated, null when it was or needed nothing
     */
    public function projectMoved($projectId, $fromWorkspaceId, $toWorkspaceId)
    {
        if ($this->isBlank($projectId) || $this->isBlank($toWorkspaceId)) {
            return null;
        }
        $row = $this->findRow((string) $projectId);
        if ($row && AiSettingValues::isOn($row->enabled) && !$this->isBlank($row->agentId)
            && $this->agents->workspaceIdOf((string) $row->agentId) !== (string) $toWorkspaceId
        ) {
            $error = $this->disable($row);
            if ($error !== null) {
                return $error;
            }
        }
        return $this->coverJoined((string) $projectId, (string) $toWorkspaceId);
    }

    /**
     * @param  string $projectId
     * @param  string $workspaceId
     * @return string|null
     */
    protected function coverJoined($projectId, $workspaceId)
    {
        $agentId = $this->agents->of($workspaceId);
        return $agentId === null ? null : $this->cover($projectId, $agentId);
    }

    /**
     * Enable the project's row with the agent acting, creating it if missing.
     *
     * @param  string $projectId
     * @param  string $agentId
     * @return string|null
     */
    protected function cover($projectId, $agentId)
    {
        $row = $this->findRow($projectId);
        if (!$row) {
            $row = $this->newRow();
            $row->id = create_guid();
            $row->projectId = $projectId;
        } elseif ((string) $row->agentId === $agentId && AiSettingValues::isOn($row->enabled)
            && !AiSettingValues::isOn($row->deleted ?? null)
        ) {
            return null;
        }
        $row->enabled = '1';
        $row->agentId = $agentId;
        // A deleted row comes back: softDeleteBehavior clears deleted on every save that is not a delete.
        return $this->save($row);
    }

    /**
     * @param  object $row
     * @return string|null
     */
    protected function disable($row)
    {
        $row->enabled = '0';
        return $this->save($row);
    }

    /**
     * @param  object $row
     * @return string|null The row's first validation message, null when saved
     */
    protected function save($row)
    {
        if ($row->save()) {
            return null;
        }
        $messages = $row->getMessages();
        $first = $messages ? reset($messages) : null;
        return 'Could not save the AI settings of project ' . $row->projectId . ': '
            . ($first ? $first->getMessage() : 'unknown error');
    }

    /**
     * @param  string|null $error
     * @return void
     * @throws \RuntimeException
     */
    private function orThrow($error)
    {
        if ($error !== null) {
            throw new \RuntimeException($error);
        }
    }

    /**
     * The project's row, deleted or not: Projectai.projectId is unique among all rows.
     *
     * @param  string $projectId
     * @return Projectai|null
     */
    protected function findRow($projectId)
    {
        $row = Projectai::findFirst([
            'conditions' => 'projectId = :projectId:',
            'bind' => ['projectId' => $projectId],
        ]);
        return $row ?: null;
    }

    /**
     * The enabled rows the agent acts on, of live projects only: a deleted
     * project's row no longer passes the Projectai rules, and no AI reaches it.
     *
     * @param  string $agentId
     * @return iterable
     */
    protected function enabledRowsOf($agentId)
    {
        return Projectai::find([
            'conditions' => 'agentId = :agentId: AND enabled = true AND deleted = false AND projectId IN '
                . '(SELECT LiveProject.id FROM Gaia\\MVC\\Models\\Project LiveProject WHERE LiveProject.deleted = 0)',
            'bind' => ['agentId' => $agentId],
        ]);
    }

    /**
     * @return Projectai
     */
    protected function newRow()
    {
        return new Projectai();
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private function isBlank($value)
    {
        return $value === null || (string) $value === '';
    }
}
