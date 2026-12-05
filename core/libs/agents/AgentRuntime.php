<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents;

use Gaia\Libraries\Authorization\RuntimeBinding;
use Gaia\Libraries\Authorization\ServiceClients;
use Gaia\Libraries\Workspaces\WorkspaceRuntime;
use Gaia\MVC\Models\Serviceclient;

/**
 * The rule that an agent may be bound to its own runtime client, which then
 * serves it in place of its workspace's runtime (RBAC D-080, amending D-073):
 * `Agent.runtimeId` names a live, active service client of kind runtime or
 * ares. An agent without its own binding is served by its workspace's runtime
 * ({@see WorkspaceRuntime}).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentRuntime implements RuntimeBinding
{
    /**
     * The service client kinds an agent may be bound to.
     */
    const KINDS = ['runtime', 'ares'];

    const NOT_A_RUNTIME = 'runtimeId must be the id of an active service client of kind runtime or ares.';

    /**
     * @var WorkspaceRuntime
     */
    private $workspaces;

    /**
     * @param WorkspaceRuntime|null $workspaces The workspace binding an agent without its own falls back to
     */
    public function __construct(?WorkspaceRuntime $workspaces = null)
    {
        $this->workspaces = $workspaces ?: new WorkspaceRuntime();
    }

    /**
     * Why a service client cannot be bound to an agent, or null when it can:
     * it must be a live, active service client of kind runtime or ares. An
     * empty value (no binding of its own) is always allowed.
     *
     * @param  mixed $runtimeId
     * @return string|null
     */
    public function bindingError($runtimeId)
    {
        if ($runtimeId === null || (string) $runtimeId === '') {
            return null;
        }

        $client = $this->findServiceClient((string) $runtimeId);
        if (!$client
            || !in_array((string) $client->kind, self::KINDS, true)
            || (string) $client->status !== ServiceClients::STATUS_ACTIVE
        ) {
            return self::NOT_A_RUNTIME;
        }

        return null;
    }

    /**
     * Whether the save sets or changes the binding, so it must be checked;
     * an unchanged binding to a since disabled client is kept.
     *
     * @param  array|null $snapshot  The stored row, null for a new record
     * @param  mixed      $runtimeId The value being saved
     * @return bool
     */
    public function isChange($snapshot, $runtimeId)
    {
        $stored = is_array($snapshot) && isset($snapshot['runtimeId']) ? (string) $snapshot['runtimeId'] : '';

        return $stored !== (string) $runtimeId;
    }

    /**
     * Whether the service client serves the agent: the agent's own runtime
     * when it has one, else the runtime its workspace is bound to.
     *
     * @param  string $serviceClientId The Serviceclient record id
     * @param  object $agent           An agent (runtimeId, workspaceId)
     * @return bool
     */
    public function serves($serviceClientId, $agent)
    {
        if ((string) $serviceClientId === '') {
            return false;
        }

        $own = isset($agent->runtimeId) ? (string) $agent->runtimeId : '';
        if ($own !== '') {
            return $own === (string) $serviceClientId;
        }

        return $this->workspaces->serves((string) $serviceClientId, $agent->workspaceId ?? null);
    }

    /**
     * The live service client with the record id, or null.
     *
     * @param  string $id
     * @return Serviceclient|null
     */
    protected function findServiceClient($id)
    {
        return Serviceclient::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $id],
        ]) ?: null;
    }
}
