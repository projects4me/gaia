<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

use Gaia\MVC\Models\Agent;

/**
 * Finds agents for AI for all projects (Docs D-019): a workspace's covering
 * agent, the live one with `aiAllProjects` on, and the workspace an agent
 * belongs to.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CoveringAgents
{
    /**
     * The id of the workspace's live AI-for-all-projects agent, null for none.
     *
     * @param  string $workspaceId
     * @return string|null
     */
    public function of($workspaceId)
    {
        $agent = Agent::findFirst([
            'conditions' => 'workspaceId = :workspaceId: AND aiAllProjects = true AND deleted = false',
            'bind' => ['workspaceId' => (string) $workspaceId],
            'columns' => 'id',
        ]);
        return $agent ? (string) $agent->id : null;
    }

    /**
     * The workspace of an agent, deleted or not; null when it is unknown.
     *
     * @param  string $agentId
     * @return string|null
     */
    public function workspaceIdOf($agentId)
    {
        $agent = Agent::findFirst([
            'conditions' => 'id = :id:',
            'bind' => ['id' => (string) $agentId],
            'columns' => 'workspaceId',
        ]);
        $workspaceId = $agent ? (string) ($agent->workspaceId ?? '') : '';
        return $workspaceId === '' ? null : $workspaceId;
    }
}
