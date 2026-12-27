<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\MVC\Models\Agentblock;

/**
 * Gives the blocks of one signature in one project one blocker issue (Agent runtime D-005), run in the report's
 * transaction once a block is reported (and classified) or reported again. Under the signature's lock it takes the
 * project's unresolved blocks of the signature reported within `agent.blocker.windowMinutes` and the open issue already recorded as its blocker,
 * and lets BlockerGrouping decide; a new blocker issue is created by BlockerIssues, and a recorded one is locked
 * and checked open before blocks join it. Each joining block is linked from
 * the blocker (`blocks`), gets its blockerIssueId and, while open, loses its nextRetryAt and its retry timer: it waits
 * for the blocker issue to be done. A block whose issue cannot be linked to the blocker is left as it is.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SignatureBlockerDetector
{
    private AgentBlockers $blockers;

    private AgentBlockRetries $retries;

    private BlockerGrouping $grouping;

    private BlockerIssues $issues;

    private int $windowMinutes;

    private ?BlockRetryTimer $timer;

    /**
     * @param AgentBlockers        $blockers
     * @param AgentBlockRetries    $retries
     * @param BlockerGrouping      $grouping
     * @param BlockerIssues        $issues
     * @param int                  $windowMinutes agent.blocker.windowMinutes
     * @param BlockRetryTimer|null $timer null cancels on Gaia's shared `db`
     */
    public function __construct(
        AgentBlockers $blockers,
        AgentBlockRetries $retries,
        BlockerGrouping $grouping,
        BlockerIssues $issues,
        int $windowMinutes,
        ?BlockRetryTimer $timer = null
    ) {
        $this->blockers = $blockers;
        $this->retries = $retries;
        $this->grouping = $grouping;
        $this->issues = $issues;
        $this->windowMinutes = $windowMinutes;
        $this->timer = $timer;
    }

    /**
     * The detector with the limits catalog's window.
     *
     * @param  LimitResolver|null $limits null reads the config
     * @return self
     */
    public static function fromLimits(?LimitResolver $limits = null): self
    {
        $limits = $limits ?? LimitResolver::fromConfig();
        $blockers = new AgentBlockers();
        $retries = new AgentBlockRetries();

        return new self(
            $blockers,
            $retries,
            new BlockerGrouping(),
            new BlockerIssues($blockers, $retries),
            (int) $limits->effective('agent.blocker.windowMinutes')
        );
    }

    /**
     * @param  Agentblock         $block The block just reported (or reported again).
     * @param  \DateTimeImmutable $now
     * @return string|null the blocker issue the signature's blocks now share; null when they share none
     * @throws \RuntimeException When the blocker issue, a link or a block cannot be saved
     */
    public function detect(Agentblock $block, \DateTimeImmutable $now): ?string
    {
        $hash = (string) $block->signatureHash;
        $projectId = (string) $block->projectId;
        if ($hash === '' || $projectId === '' || (string) $block->status === V::STATUS_RESOLVED) {
            return null;
        }
        $this->blockers->lockSignature($projectId, $hash);
        $since = $now->modify('-' . $this->windowMinutes . ' minutes')->format('Y-m-d H:i:s');
        $candidates = [];
        foreach ($this->blockers->candidates($projectId, $hash, $since) as $candidate) {
            $candidates[(string) $candidate->id] = $candidate;
        }
        // A blocker that is done (or gone, or outside the project) no longer holds its blocks: they may group again.
        $open = [];
        $plan = $this->grouping->decide(array_map(function (Agentblock $candidate) use (&$open, $projectId) {
            $blocker = (string) $candidate->blockerIssueId;
            if ($blocker !== '' && !isset($open[$blocker])) {
                $open[$blocker] = $this->blockers->isOpenBlocker($blocker, $projectId);
            }

            return [
                'id' => (string) $candidate->id,
                'issueId' => (string) $candidate->issueId,
                'blockerIssueId' => $blocker !== '' && $open[$blocker] ? $blocker : null,
                'firstBlockedAt' => (string) $candidate->firstBlockedAt,
            ];
        }, array_values($candidates)), $this->blockers->recordedBlocker($projectId, $hash));
        if ($plan === null) {
            return null;
        }
        if ($plan['blockerIssueId'] !== null && !$this->blockers->lockOpenBlocker($plan['blockerIssueId'], $projectId)) {
            // The blocker was moved to done meanwhile; its release has run or will run without these blocks.
            return null;
        }

        $members = array_map(function (array $member) use ($candidates) {
            return $candidates[$member['id']];
        }, $plan['members']);
        $first = $members[0];
        $agent = $this->retries->agent((string) $first->agentId);
        if ($agent === null) {
            return null;
        }
        $blockerIssueId = $plan['blockerIssueId'] ?? $this->issues->create($first, $agent, $members);
        if ($blockerIssueId === null) {
            return null;
        }
        foreach ($members as $member) {
            if ($this->issues->link($blockerIssueId, (string) $member->issueId, (string) $agent->userId)) {
                $this->join($member, $blockerIssueId);
            }
        }

        return $blockerIssueId;
    }

    /**
     * @param  Agentblock $block
     * @param  string     $blockerIssueId
     * @return void
     * @throws \RuntimeException When the block cannot be saved
     */
    private function join(Agentblock $block, string $blockerIssueId): void
    {
        $nextRetryAt = $block->nextRetryAt;
        $open = (string) $block->status === V::STATUS_OPEN;
        if ((string) $block->blockerIssueId !== $blockerIssueId || ($open && $nextRetryAt !== null)) {
            $block->blockerIssueId = $blockerIssueId;
            if ($open) {
                $block->nextRetryAt = null;
            }
            if (!$block->save()) {
                $messages = array_map('strval', (array) $block->getMessages());
                throw new \RuntimeException('The agent block could not join its blocker: ' . implode('; ', $messages));
            }
        }
        if ($open) {
            $this->timer()->cancel((string) $block->id, (int) $block->retryCount, $nextRetryAt);
        }
    }

    /**
     * @return BlockRetryTimer
     */
    private function timer(): BlockRetryTimer
    {
        if ($this->timer === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->timer = new BlockRetryTimer(new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        }

        return $this->timer;
    }
}
