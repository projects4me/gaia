<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * Queues an agent block's retry timer (Agent runtime D-004): an expected `agent.block.retry` job on the agent lane,
 * due when the block's retry is (or at once, to escalate it), with the block id as its payload. The timer of a
 * block's retry is keyed `block:<id>:<retryCount>`, so it is queued once per retry; a timer waiting for a calm or
 * healthy runtime is keyed by its due time too, so the timer that re-arms it can queue it while it still runs.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryTimer
{
    public const KIND = 'agent.block.retry';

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
     * @param  string $blockId
     * @param  int    $retryCount
     * @return string
     */
    public static function key(string $blockId, int $retryCount): string
    {
        return "block:{$blockId}:{$retryCount}";
    }

    /**
     * Queues the block's retry timer.
     *
     * @param  string             $blockId
     * @param  int                $retryCount The block's retries so far.
     * @param  \DateTimeImmutable $dueAt
     * @return void
     */
    public function queue(string $blockId, int $retryCount, \DateTimeImmutable $dueAt): void
    {
        $this->enqueue($blockId, self::key($blockId, $retryCount), $dueAt);
    }

    /**
     * Queues the timer again for a retry that waits for its runtime.
     *
     * @param  string             $blockId
     * @param  int                $retryCount
     * @param  \DateTimeImmutable $dueAt
     * @return void
     */
    public function rearm(string $blockId, int $retryCount, \DateTimeImmutable $dueAt): void
    {
        $this->enqueue($blockId, self::key($blockId, $retryCount) . ':rearm:' . $dueAt->getTimestamp(), $dueAt);
    }

    /**
     * @param  string             $blockId
     * @param  string             $key
     * @param  \DateTimeImmutable $dueAt
     * @return void
     */
    private function enqueue(string $blockId, string $key, \DateTimeImmutable $dueAt): void
    {
        $this->jobs->enqueue(new NewJob(self::LANE, self::KIND, ['blockId' => $blockId], [
            'dueAt' => $dueAt,
            'expected' => true,
            'idempotencyKey' => $key,
        ]));
    }
}
