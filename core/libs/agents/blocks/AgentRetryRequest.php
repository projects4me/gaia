<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentblock;

/**
 * The retry request a block moved to retry_due hands to AgentRetryRequests (Agent runtime D-004, D-005): the block,
 * its issue and agent, the attempt (its retry count), the agent's user and whether any runtime may take the agent's
 * work (it has delegation scopes, live-updates D-012).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class AgentRetryRequest
{
    /**
     * @param  Agentblock $block A block that has just moved to retry_due.
     * @param  Agent      $agent Its agent.
     * @return array blockId, issueId, agentId, attempt, agentUserId and delegable
     */
    public static function of(Agentblock $block, Agent $agent): array
    {
        $scopes = trim((string) ($agent->delegationScopes ?? ''));

        return [
            'blockId' => (string) $block->id,
            'issueId' => (string) $block->issueId,
            'agentId' => (string) $block->agentId,
            'attempt' => (int) $block->retryCount,
            'agentUserId' => (string) $agent->userId,
            'delegable' => $scopes !== '' && $scopes !== '[]',
        ];
    }

    private function __construct()
    {
    }
}
