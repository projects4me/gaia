<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Agents\Blocks\AgentBlockEscalation;
use Gaia\Libraries\Agents\Blocks\AgentBlockRetries;
use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Agents\Blocks\AgentRetryRequests;
use Gaia\Libraries\Agents\Blocks\BlockRetryDecision;
use Gaia\Libraries\Agents\Blocks\BlockRetryRules;
use Gaia\Libraries\Agents\Blocks\BlockRetryTimer;
use Gaia\Libraries\Agents\Blocks\BlockRetryTimes;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\RuntimeHealthJudge;
use Gaia\Libraries\Runtime\RuntimeHealthReports;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentblock;
use Gaia\MVC\Models\Issue;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRetryLiveEvents;

/**
 * Runs an agent block's retry timer (`agent.block.retry`, Agent runtime D-004), in the job's transaction, with the
 * block's row locked, and applies what BlockRetryDecision decides:
 *
 * - skip: nothing;
 * - wait (a person is expected to act, BlockRetryRules): the block stays open with no nextRetryAt and no timer;
 * - escalate: AgentBlockEscalation;
 * - rearm (a contention block's runtime is not calm, a service_down block's not healthy, RuntimeHealthJudge; the
 *   runtime is the agent's own, else its workspace's; none counts as not ready): nextRetryAt and a timer at the next
 *   look;
 * - retry: the block moves to retry_due, which counts the retry and writes the retried event, and once the job has
 *   committed agent.retry.requested goes to the agent's runtime (fail-open: a failed publish is logged).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockRetryHandler implements JobHandler
{
    private ?AgentBlockRetries $retries;
    private ?BlockRetryTimes $times;
    private ?BlockRetryRules $rules;
    private ?RuntimeHealthJudge $health;
    private ?AgentBlockEscalation $escalation;
    private ?BlockRetryTimer $timer;
    private ?AgentRetryRequests $requests;

    /**
     * Each null is built on first use, with the config, the limits and Gaia's shared `db`.
     *
     * @param AgentBlockRetries|null    $retries
     * @param BlockRetryTimes|null      $times
     * @param BlockRetryRules|null      $rules
     * @param RuntimeHealthJudge|null   $health
     * @param AgentBlockEscalation|null $escalation
     * @param BlockRetryTimer|null      $timer
     * @param AgentRetryRequests|null   $requests
     */
    public function __construct(
        ?AgentBlockRetries $retries = null,
        ?BlockRetryTimes $times = null,
        ?BlockRetryRules $rules = null,
        ?RuntimeHealthJudge $health = null,
        ?AgentBlockEscalation $escalation = null,
        ?BlockRetryTimer $timer = null,
        ?AgentRetryRequests $requests = null
    ) {
        $this->retries = $retries;
        $this->times = $times;
        $this->rules = $rules;
        $this->health = $health;
        $this->escalation = $escalation;
        $this->timer = $timer;
        $this->requests = $requests;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return BlockRetryTimer::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $blockId = $job->payload()['blockId'] ?? null;
        if (!is_string($blockId) || $blockId === '') {
            throw new NonRetryableJobError('An agent.block.retry job needs a blockId.');
        }
        $retries = $this->retries();
        $block = $retries->lockedBlock($blockId);
        if ($block === null) {
            return;
        }
        $issue = $retries->issue((string) $block->issueId);
        $agent = $retries->agent((string) $block->agentId);
        if ($issue === null || $agent === null) {
            return;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        list($action, $detail) = (new BlockRetryDecision($this->times()))->decide(
            (string) $block->status,
            (string) $block->class,
            $retries->retriesOf((string) $block->issueId, (string) $block->signatureHash),
            (string) $block->firstBlockedAt,
            $this->rules()->personExpected($issue->status, $issue->assignee, (string) $agent->userId),
            function () use ($block, $issue, $agent) {
                return $this->runtimeReady($block, $issue, $agent);
            },
            $now
        );
        if ($action === BlockRetryDecision::WAIT) {
            $this->setNextRetryAt($block, null);
            return;
        }
        if ($action === BlockRetryDecision::ESCALATE) {
            $this->escalation()->escalate($block, $issue, $agent, (string) $detail);
            return;
        }
        if ($action === BlockRetryDecision::REARM) {
            $this->setNextRetryAt($block, $detail->format('Y-m-d H:i:s'));
            $this->timer()->rearm((string) $block->id, (int) $block->retryCount, $detail);
            return;
        }
        if ($action !== BlockRetryDecision::RETRY) {
            return;
        }

        $block->status = V::STATUS_RETRY_DUE;
        $block->nextRetryAt = null;
        $this->save($block);
        $retry = [
            'blockId' => (string) $block->id,
            'issueId' => (string) $block->issueId,
            'agentId' => (string) $block->agentId,
            'attempt' => (int) $block->retryCount,
            'agentUserId' => (string) $agent->userId,
            'delegable' => $this->delegable($agent),
        ];
        $requests = $this->requests();
        $context->afterCommit(function () use ($requests, $retry) {
            $requests->retryRequested($retry);
        });
    }

    /**
     * Whether the agent's runtime may take the retry: calm (for every repository of the issue's project, or by its
     * load when the project has none) for contention, healthy for service_down.
     *
     * @param  Agentblock $block
     * @param  Issue      $issue
     * @param  Agent      $agent
     * @return bool
     */
    private function runtimeReady(Agentblock $block, Issue $issue, Agent $agent): bool
    {
        $runtimeId = $this->retries()->runtimeOf($agent);
        if ($runtimeId === '') {
            return false;
        }
        if ((string) $block->class !== 'contention') {
            return $this->health()->isHealthy($runtimeId);
        }
        $repositories = $this->retries()->repositoriesOf((string) $issue->projectId) ?: [''];
        foreach ($repositories as $repository) {
            if (!$this->health()->isCalm($runtimeId, $repository)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Agent $agent
     * @return bool Whether any runtime may take the agent's work (it has delegation scopes, live-updates D-012).
     */
    private function delegable(Agent $agent): bool
    {
        $scopes = trim((string) ($agent->delegationScopes ?? ''));

        return $scopes !== '' && $scopes !== '[]';
    }

    /**
     * @param  Agentblock  $block
     * @param  string|null $at
     * @return void
     */
    private function setNextRetryAt(Agentblock $block, ?string $at): void
    {
        if ((string) ($block->nextRetryAt ?? '') === (string) $at) {
            return;
        }
        $block->nextRetryAt = $at;
        $this->save($block);
    }

    /**
     * @param  Agentblock $block
     * @return void
     * @throws \RuntimeException When the block cannot be saved (the job is retried)
     */
    private function save(Agentblock $block): void
    {
        if (!$block->save()) {
            $messages = array_map('strval', (array) $block->getMessages());
            throw new \RuntimeException('The agent block could not be saved: ' . implode('; ', $messages));
        }
    }

    /**
     * @return AgentBlockRetries
     */
    private function retries(): AgentBlockRetries
    {
        return $this->retries = $this->retries ?? new AgentBlockRetries();
    }

    /**
     * @return BlockRetryTimes
     */
    private function times(): BlockRetryTimes
    {
        return $this->times = $this->times ?? BlockRetryTimes::fromLimits();
    }

    /**
     * @return BlockRetryRules
     */
    private function rules(): BlockRetryRules
    {
        return $this->rules = $this->rules ?? BlockRetryRules::fromConfig();
    }

    /**
     * @return RuntimeHealthJudge
     */
    private function health(): RuntimeHealthJudge
    {
        if ($this->health === null) {
            $this->health = RuntimeHealthJudge::fromLimits(new RuntimeHealthReports($this->db()));
        }

        return $this->health;
    }

    /**
     * @return AgentBlockEscalation
     */
    private function escalation(): AgentBlockEscalation
    {
        return $this->escalation = $this->escalation ?? new AgentBlockEscalation($this->retries(), $this->rules());
    }

    /**
     * @return BlockRetryTimer
     */
    private function timer(): BlockRetryTimer
    {
        if ($this->timer === null) {
            $this->timer = new BlockRetryTimer(new PostgresJobQueue($this->db(), RuntimeConfig::fromSettings()));
        }

        return $this->timer;
    }

    /**
     * @return AgentRetryRequests
     */
    private function requests(): AgentRetryRequests
    {
        return $this->requests = $this->requests ?? new AgentRetryLiveEvents();
    }

    /**
     * @return \Phalcon\Db\Adapter\AdapterInterface
     */
    private function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
