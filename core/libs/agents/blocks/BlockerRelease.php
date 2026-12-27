<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * Queues the release of the blocks that wait for a blocker issue that has just been done (Agent runtime D-005): an
 * expected `agent.blocker.release` job on the agent lane, due at once, with the issue id as its payload, keyed
 * `blocker:<issueId>:done:<epoch>` so each time the issue is done is released once.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockerRelease
{
    public const KIND = 'agent.blocker.release';

    public const LANE = SideEffectClass::LANE_AGENT;

    private JobQueue $jobs;

    /**
     * @param JobQueue $jobs Queues on the connection of the caller's transaction.
     */
    public function __construct(JobQueue $jobs)
    {
        $this->jobs = $jobs;
    }

    /**
     * @param  string             $blockerIssueId
     * @param  \DateTimeImmutable $now
     * @return void
     */
    public function queue(string $blockerIssueId, \DateTimeImmutable $now): void
    {
        $this->jobs->enqueue(new NewJob(self::LANE, self::KIND, ['issueId' => $blockerIssueId], [
            'dueAt' => $now,
            'expected' => true,
            'idempotencyKey' => "blocker:{$blockerIssueId}:done:" . $now->getTimestamp(),
        ]));
    }
}
