<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Issues\IssueDoneStatuses;

/**
 * What an agent's hand-off does to its blocks (Agent runtime D-004): a hand-off reported while a block of the issue is
 * being retried (retry_due or retrying) means the retry worked, so each such block of the agent is resolved as
 * retried_ok, or as fixed_by_issue by its blocker issue when it has one that is done (Agent runtime D-005: the block
 * was released when its blocker was done). A hand-off that names its block resolves only that block. Each resolve writes its resolved event (agentblockBehavior); one that cannot be saved throws, so the
 * caller's transaction rolls back.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockHandOffs
{
    private AgentBlockRetries $retries;

    private IssueDoneStatuses $done;

    /**
     * @param AgentBlockRetries|null $retries
     * @param IssueDoneStatuses|null $done
     */
    public function __construct(?AgentBlockRetries $retries = null, ?IssueDoneStatuses $done = null)
    {
        $this->retries = $retries ?? new AgentBlockRetries();
        $this->done = $done ?? new IssueDoneStatuses();
    }

    /**
     * @param  string $issueId
     * @param  string      $agentId
     * @param  string|null $blockId The block the hand-off names; null resolves every retried block of the agent.
     * @return int The blocks resolved.
     * @throws \RuntimeException When a block cannot be resolved
     */
    public function resolveRetried(string $issueId, string $agentId, ?string $blockId = null): int
    {
        $resolved = 0;
        foreach ($this->retries->retryingBlocks($issueId, $agentId) as $block) {
            if ($blockId !== null && (string) $block->id !== $blockId) {
                continue;
            }
            $block->status = V::STATUS_RESOLVED;
            $blocker = (string) ($block->blockerIssueId ?? '');
            if ($blocker !== '' && $this->done->isIssueDone($blocker)) {
                $block->resolution = V::RESOLUTION_FIXED_BY_ISSUE;
                $block->resolvedByIssueId = $blocker;
            } else {
                $block->resolution = V::RESOLUTION_RETRIED_OK;
            }
            if (!$block->save()) {
                $messages = array_map('strval', (array) $block->getMessages());
                throw new \RuntimeException('The retried agent block could not be resolved: ' . implode('; ', $messages));
            }
            $resolved++;
        }

        return $resolved;
    }
}
