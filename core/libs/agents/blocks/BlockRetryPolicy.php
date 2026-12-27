<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Mvc\ModelInterface;

/**
 * Plans the retry of a block that is (again) open and queues its timer (Agent runtime D-004). The block's next retry
 * comes from its class and the retries already made on its issue for its signature (BlockRetryTimes); a block that is
 * not retried gets no nextRetryAt and a timer due at once, which escalates it (AgentBlockRetryHandler). The timer is
 * queued on Gaia's shared connection, so it commits with the block.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryPolicy
{
    private BlockRetryTimes $times;

    private AgentBlockRetries $retries;

    private ?BlockRetryTimer $timer;

    /**
     * @param BlockRetryTimes        $times
     * @param AgentBlockRetries      $retries
     * @param BlockRetryTimer|null   $timer null queues on Gaia's shared `db`
     */
    public function __construct(BlockRetryTimes $times, AgentBlockRetries $retries, ?BlockRetryTimer $timer = null)
    {
        $this->times = $times;
        $this->retries = $retries;
        $this->timer = $timer;
    }

    /**
     * The policy with the limits catalog's times.
     *
     * @return self
     */
    public static function fromLimits(): self
    {
        return new self(BlockRetryTimes::fromLimits(), new AgentBlockRetries());
    }

    /**
     * When the block's next retry is due.
     *
     * @param  ModelInterface     $block An open agent block, its class, issue, hash and firstBlockedAt set.
     * @param  \DateTimeImmutable $now
     * @return string|null UTC date and time; null when the block is escalated rather than retried
     */
    public function nextRetryAt(ModelInterface $block, \DateTimeImmutable $now): ?string
    {
        $retries = $this->retries->retriesOf((string) $block->issueId, (string) $block->signatureHash);
        $at = $this->times->nextRetryAt((string) $block->class, $retries, (string) $block->firstBlockedAt, $now);

        return $at === null ? null : $at->format('Y-m-d H:i:s');
    }

    /**
     * Queues the block's retry timer: due at its nextRetryAt, or at once when it has none (to escalate it).
     *
     * @param  ModelInterface     $block The saved agent block.
     * @param  \DateTimeImmutable $now
     * @return void
     */
    public function queue(ModelInterface $block, \DateTimeImmutable $now): void
    {
        $next = (string) ($block->nextRetryAt ?? '');
        $dueAt = $next === '' ? $now : new \DateTimeImmutable($next, new \DateTimeZone('UTC'));
        $this->timer()->queue((string) $block->id, (int) $block->retryCount, $dueAt);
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
