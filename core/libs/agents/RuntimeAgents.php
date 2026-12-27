<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Serviceclient;

/**
 * Whether the service client a request signed in as (its oauth client id) serves an agent: the agent's own runtime
 * when it has one, else its workspace's runtime (Rbac D-073, D-080; `AgentRuntime::serves`). A runtime reports blocks
 * and events only for the agents it serves (Agent runtime D-001).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeAgents
{
    /**
     * @var AgentRuntime
     */
    private $agentRuntime;

    /**
     * @param AgentRuntime|null $agentRuntime
     */
    public function __construct(?AgentRuntime $agentRuntime = null)
    {
        $this->agentRuntime = $agentRuntime ?: new AgentRuntime();
    }

    /**
     * @param  string $oauthClientId The calling service's oauth client id (`Serviceclient.clientId`).
     * @param  string $agentId
     * @return bool
     */
    public function serves(string $oauthClientId, string $agentId): bool
    {
        if ($oauthClientId === '' || $agentId === '') {
            return false;
        }
        $client = $this->findClient($oauthClientId);
        $agent = $client ? $this->findAgent($agentId) : null;

        return $agent !== null && $this->agentRuntime->serves((string) $client->id, $agent);
    }

    /**
     * @param  string $oauthClientId
     * @return Serviceclient|null
     */
    protected function findClient(string $oauthClientId)
    {
        return Serviceclient::findFirst([
            'conditions' => 'clientId = :clientId: AND deleted = false',
            'bind' => ['clientId' => $oauthClientId],
        ]) ?: null;
    }

    /**
     * @param  string $agentId
     * @return Agent|null
     */
    protected function findAgent(string $agentId)
    {
        return Agent::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $agentId],
        ]) ?: null;
    }
}
