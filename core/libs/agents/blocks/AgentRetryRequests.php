<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * Tells an agent's runtime that a blocked issue is due for its retry (Agent runtime D-004). The request carries ids
 * only; the runtime reads the block and the issue from Gaia.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface AgentRetryRequests
{
    /**
     * @param  array $retry blockId, issueId, agentId, attempt (the block's retry count), agentUserId and delegable
     * @return void
     * @throws \RuntimeException When Hermes did not take the request
     */
    public function retryRequested(array $retry): void;
}
