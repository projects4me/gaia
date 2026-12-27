<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Agents\Blocks\AgentBlockers;
use Gaia\Libraries\Agents\Blocks\AgentBlockRetries;
use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Agents\Blocks\AgentRetryRequest;
use Gaia\Libraries\Agents\Blocks\AgentRetryRequests;
use Gaia\Libraries\Agents\Blocks\BlockerRelease;
use Gaia\Libraries\Issues\IssueDoneStatuses;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRetryLiveEvents;

/**
 * Runs the release of a done blocker issue (`agent.blocker.release`, Agent runtime D-005), in the job's transaction:
 * while the issue is still done, each block that waits for it (open or escalated), its row locked, moves to
 * retry_due, which counts the retry and writes the retried event, and once the job has committed
 * agent.retry.requested goes to the agent's runtime, the same path as a timed retry (D-004; fail-open: a failed
 * publish is logged). The block keeps its blockerIssueId, so its hand-off resolves it as fixed_by_issue.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockerReleaseHandler implements JobHandler
{
    private ?AgentBlockers $blockers;
    private ?AgentBlockRetries $retries;
    private ?IssueDoneStatuses $done;
    private ?AgentRetryRequests $requests;

    /**
     * Each null is built on first use.
     *
     * @param AgentBlockers|null      $blockers
     * @param AgentBlockRetries|null  $retries
     * @param IssueDoneStatuses|null  $done
     * @param AgentRetryRequests|null $requests
     */
    public function __construct(
        ?AgentBlockers $blockers = null,
        ?AgentBlockRetries $retries = null,
        ?IssueDoneStatuses $done = null,
        ?AgentRetryRequests $requests = null
    ) {
        $this->blockers = $blockers;
        $this->retries = $retries;
        $this->done = $done;
        $this->requests = $requests;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return BlockerRelease::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $issueId = $job->payload()['issueId'] ?? null;
        if (!is_string($issueId) || $issueId === '') {
            throw new NonRetryableJobError('An agent.blocker.release job needs an issueId.');
        }
        $this->done = $this->done ?? new IssueDoneStatuses();
        if (!$this->done->isIssueDone($issueId)) {
            return;
        }
        $this->blockers = $this->blockers ?? new AgentBlockers();
        $this->retries = $this->retries ?? new AgentBlockRetries();
        $retries = [];
        foreach ($this->blockers->waitingBlocks($issueId) as $waiting) {
            $block = $this->retries->lockedBlock((string) $waiting->id);
            if ($block === null
                || (string) $block->blockerIssueId !== $issueId
                || !in_array((string) $block->status, AgentBlockers::WAITING_STATUSES, true)
            ) {
                continue;
            }
            $agent = $this->retries->agent((string) $block->agentId);
            if ($agent === null) {
                continue;
            }
            $block->status = V::STATUS_RETRY_DUE;
            $block->nextRetryAt = null;
            if (!$block->save()) {
                $messages = array_map('strval', (array) $block->getMessages());
                throw new \RuntimeException('The agent block could not be released: ' . implode('; ', $messages));
            }
            $retries[] = AgentRetryRequest::of($block, $agent);
        }
        if ($retries === []) {
            return;
        }
        $requests = $this->requests = $this->requests ?? new AgentRetryLiveEvents();
        foreach ($retries as $retry) {
            // One callback each, so a publish that fails is logged and the next one still goes.
            $context->afterCommit(function () use ($requests, $retry) {
                $requests->retryRequested($retry);
            });
        }
    }
}
