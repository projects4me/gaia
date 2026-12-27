<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Issues\IssueLinkRules;
use Gaia\Libraries\Issues\IssueLinks;
use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentblock;
use Gaia\MVC\Models\Issue;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Writes blocker issues and their links (Agent runtime D-005): the Bug that stands for a signature, in the project of
 * the issue blocked first, created by the agent's user and assigned to the agent's sponsor (the agent's user when it
 * has none), status new; and the `blocks` link from it to each blocked issue, written as the agent's user.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockerIssues
{
    /**
     * The status a new blocker issue starts in.
     */
    private const NEW_STATUS = 'new';

    private const PRIORITY = 'high';

    private AgentBlockers $blockers;

    private AgentBlockRetries $retries;

    private WorkflowRecords $records;

    private IssueLinks $links;

    private BlockerIssueText $text;

    /**
     * @param AgentBlockers          $blockers
     * @param AgentBlockRetries      $retries
     * @param WorkflowRecords|null   $records
     * @param IssueLinks|null        $links
     * @param BlockerIssueText|null  $text
     */
    public function __construct(
        AgentBlockers $blockers,
        AgentBlockRetries $retries,
        ?WorkflowRecords $records = null,
        ?IssueLinks $links = null,
        ?BlockerIssueText $text = null
    ) {
        $this->blockers = $blockers;
        $this->retries = $retries;
        $this->records = $records ?? new WorkflowRecords();
        $this->links = $links ?? new IssueLinks();
        $this->text = $text ?? new BlockerIssueText();
    }

    /**
     * Creates the blocker issue of the block's signature.
     *
     * @param  Agentblock   $first   The block of the issue blocked first.
     * @param  Agent        $agent   Its agent.
     * @param  Agentblock[] $members The blocks the issue blocks.
     * @return string|null the new issue's id; null when its project has no Bug type or the issue is gone
     * @throws WorkflowStepException When the issue cannot be saved
     */
    public function create(Agentblock $first, Agent $agent, array $members): ?string
    {
        $issue = $this->retries->issue((string) $first->issueId);
        $projectId = $issue ? (string) $issue->projectId : '';
        $typeId = $projectId === '' ? null : $this->blockers->bugType($projectId);
        if ($typeId === null) {
            return null;
        }

        $actor = (string) $agent->userId;
        $sponsor = (string) ($agent->sponsorId ?? '');
        $values = [
            'id' => create_guid(),
            'subject' => $this->text->subject((string) $first->signature),
            'description' => $this->text->description(
                (string) $first->signature,
                (string) $first->class,
                $this->labels($members)
            ),
            'owner' => $actor,
            'reportedUser' => $actor,
            'assignee' => $sponsor !== '' ? $sponsor : $actor,
            'typeId' => $typeId,
            'priority' => self::PRIORITY,
            'projectId' => $projectId,
            'projectShortcode' => (string) $issue->projectShortcode,
            'isPlanned' => 0,
            'isReopened' => 0,
        ];
        $status = $this->retries->issueStatus($projectId, self::NEW_STATUS);
        if ($status !== null) {
            $values['statusId'] = $status['id'];
            $values['status'] = $status['name'];
        }

        return (string) $this->records->create('Issue', $values, $actor)->id;
    }

    /**
     * Links the blocker issue to a blocked issue (`blocks`, from the blocker), unless they are linked so already.
     *
     * @param  string $blockerIssueId
     * @param  string $blockedIssueId
     * @param  string $actorUserId
     * @return bool false when the link is refused (e.g. the issues are in different workspaces, Workspaces D-021)
     */
    public function link(string $blockerIssueId, string $blockedIssueId, string $actorUserId): bool
    {
        if ($this->links->exists($blockerIssueId, $blockedIssueId, IssueLinkRules::BLOCKS)) {
            return true;
        }
        try {
            $this->records->create('Issuelink', [
                'id' => create_guid(),
                'sourceIssueId' => $blockerIssueId,
                'targetIssueId' => $blockedIssueId,
                'type' => IssueLinkRules::BLOCKS,
            ], $actorUserId);
        } catch (WorkflowStepException $refused) {
            return false;
        }

        return true;
    }

    /**
     * @param  Agentblock[] $members
     * @return string[] "<shortcode>-<number> <subject>" for each blocked issue, once
     */
    private function labels(array $members): array
    {
        $labels = [];
        foreach ($members as $block) {
            $issueId = (string) $block->issueId;
            if (isset($labels[$issueId])) {
                continue;
            }
            $issue = $this->retries->issue($issueId);
            $labels[$issueId] = $issue
                ? trim($issue->projectShortcode . '-' . $issue->issueNumber . ' ' . $issue->subject)
                : $issueId;
        }

        return array_values($labels);
    }
}
