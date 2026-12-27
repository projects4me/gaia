<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentblock;
use Gaia\MVC\Models\Issue;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Escalates an agent block to the agent's sponsor (Agent runtime D-004): the block moves to escalated (which writes
 * its escalated event), its issue moves to the escalation status (feedback) and to the agent's sponsor, and one
 * comment with the retry history goes on the issue. The issue and the comment are written as the agent's user, so
 * the issue's history shows the agent handing it over. An issue status the project does not have is left as it is,
 * as is the assignee of an agent with no sponsor. A write that fails throws, so the caller's transaction rolls back.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockEscalation
{
    private AgentBlockRetries $retries;

    private BlockRetryRules $rules;

    private WorkflowRecords $records;

    private RetryHistoryComment $comment;

    /**
     * @param AgentBlockRetries        $retries
     * @param BlockRetryRules          $rules
     * @param WorkflowRecords|null     $records
     * @param RetryHistoryComment|null $comment
     */
    public function __construct(
        AgentBlockRetries $retries,
        BlockRetryRules $rules,
        ?WorkflowRecords $records = null,
        ?RetryHistoryComment $comment = null
    ) {
        $this->retries = $retries;
        $this->rules = $rules;
        $this->records = $records ?? new WorkflowRecords();
        $this->comment = $comment ?? new RetryHistoryComment();
    }

    /**
     * @param  Agentblock $block An open block.
     * @param  Issue      $issue Its issue.
     * @param  Agent      $agent Its agent.
     * @param  string     $why   Why it is escalated.
     * @return void
     * @throws \RuntimeException When the block, the issue or the comment cannot be saved
     */
    public function escalate(Agentblock $block, Issue $issue, Agent $agent, string $why): void
    {
        $block->status = V::STATUS_ESCALATED;
        $block->nextRetryAt = null;
        if (!$block->save()) {
            $messages = array_map('strval', (array) $block->getMessages());
            throw new \RuntimeException('The agent block could not be escalated: ' . implode('; ', $messages));
        }

        $actor = (string) $agent->userId;
        $values = [];
        $status = $this->retries->issueStatus((string) $issue->projectId, $this->rules->escalationStatus());
        if ($status !== null) {
            $values['statusId'] = $status['id'];
            $values['status'] = $status['name'];
        }
        $sponsor = (string) ($agent->sponsorId ?? '');
        if ($sponsor !== '') {
            $values['assignee'] = $sponsor;
        }
        if ($values !== []) {
            $this->records->update($issue, $values, $actor);
        }
        $this->records->create('Comment', [
            'id' => create_guid(),
            'comment' => $this->comment->write($why, $this->retries->history($block)),
            'relatedTo' => 'issue',
            'relatedId' => (string) $issue->id,
        ], $actor);
    }
}
