<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

use Gaia\MVC\Models\User;
use Gaia\MVC\Models\Workspace;

/**
 * Which agents may have AI for all projects on (`Agent.aiAllProjects`,
 * Docs D-019): a live, delegable agent that is the only one of its workspace
 * with it on. The check locks the workspace row, so two saves turning it on
 * in one workspace run one after the other. Keeping the projects' AI settings
 * in step is {@see WorkspaceAiCoverage}'s.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentAiCoverage
{
    const NOT_ADMIN = 'Only a workspace admin can turn AI for all projects on or off.';
    const NOT_LIVE = 'AI for all projects needs a live agent (an active or invited account).';
    const NOT_DELEGABLE = 'AI for all projects needs a delegable agent (one with delegation scopes).';
    const TAKEN = 'Another agent of this workspace already has AI for all projects turned on.';
    const LIVE_STATUSES = ['active', 'invited'];

    /**
     * @var CoveringAgents
     */
    protected $agents;

    /**
     * @param CoveringAgents|null $agents Where the workspace's covering agent is looked up
     */
    public function __construct($agents = null)
    {
        $this->agents = $agents ?: new CoveringAgents();
    }

    /**
     * Whether the save turns the switch on or off: on a create (no snapshot)
     * only turning it on counts.
     *
     * @param  array|null $snapshot
     * @param  mixed      $value
     * @return bool
     */
    public function isChange($snapshot, $value)
    {
        if (!is_array($snapshot)) {
            return AiSettingValues::isOn($value);
        }
        return AiSettingValues::isOn($snapshot['aiAllProjects'] ?? null) !== AiSettingValues::isOn($value);
    }

    /**
     * Why the agent cannot have the switch on, or null when it can. Run inside
     * the save's transaction: the workspace row stays locked until it ends.
     *
     * @param  object $agent The agent as it is being saved
     * @return string|null
     */
    public function error($agent)
    {
        $user = $this->findUser((string) ($agent->userId ?? ''));
        if (!$user || !in_array(strtolower((string) $user->accountStatus), self::LIVE_STATUSES, true)) {
            return self::NOT_LIVE;
        }
        if (!AiSettingValues::isDelegable($agent->delegationScopes ?? null)) {
            return self::NOT_DELEGABLE;
        }
        $workspaceId = (string) ($agent->workspaceId ?? '');
        $this->lockWorkspace($workspaceId);
        $covering = $workspaceId === '' ? null : $this->agents->of($workspaceId);
        if ($covering !== null && $covering !== (string) ($agent->id ?? '')) {
            return self::TAKEN;
        }
        return null;
    }

    /**
     * @param  string $userId
     * @return object|null
     */
    protected function findUser($userId)
    {
        if ($userId === '') {
            return null;
        }
        $user = User::findFirst([
            'conditions' => "id = :id: AND deleted = 0 AND type = 'agent'",
            'bind' => ['id' => $userId],
        ]);
        return $user ?: null;
    }

    /**
     * Lock the workspace row for the rest of the transaction.
     *
     * @param  string $workspaceId
     * @return void
     */
    protected function lockWorkspace($workspaceId)
    {
        if ($workspaceId === '') {
            return;
        }
        Workspace::findFirst([
            'conditions' => 'id = :id:',
            'bind' => ['id' => $workspaceId],
            'for_update' => true,
        ]);
    }
}
