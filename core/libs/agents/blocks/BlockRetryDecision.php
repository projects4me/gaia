<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;

/**
 * Decides what a block's retry timer does when it fires (Agent runtime D-004), in this order:
 *
 * 1. skip: the block is not open (resolved, escalated or already being retried);
 * 2. wait: a person is expected to act on the issue, so the block stays open with no timer;
 * 3. escalate: its class is not retried or a cap is reached (BlockRetryTimes::escalation);
 * 4. rearm: its runtime is not ready (calm for contention, healthy for service_down), so the timer looks again later;
 * 5. retry: the block is due for its retry.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryDecision
{
    public const SKIP = 'skip';
    public const WAIT = 'wait';
    public const ESCALATE = 'escalate';
    public const REARM = 'rearm';
    public const RETRY = 'retry';

    private BlockRetryTimes $times;

    /**
     * @param BlockRetryTimes $times
     */
    public function __construct(BlockRetryTimes $times)
    {
        $this->times = $times;
    }

    /**
     * @param  string             $status         The block's status.
     * @param  string             $class          The block's class.
     * @param  int                $retries        Retries made on the issue for the signature.
     * @param  string             $firstBlockedAt UTC date and time.
     * @param  bool               $personExpected Whether a person is expected to act on the issue.
     * @param  callable           $runtimeReady   () => bool, asked only when the block would be retried.
     * @param  \DateTimeImmutable $now
     * @return array [action, detail]: why for escalate, the next look (DateTimeImmutable) for rearm, else null
     */
    public function decide(
        string $status,
        string $class,
        int $retries,
        string $firstBlockedAt,
        bool $personExpected,
        callable $runtimeReady,
        \DateTimeImmutable $now
    ): array {
        if ($status !== V::STATUS_OPEN) {
            return [self::SKIP, null];
        }
        if ($personExpected) {
            return [self::WAIT, null];
        }
        $why = $this->times->escalation($class, $retries, $firstBlockedAt, $now);
        if ($why !== null) {
            return [self::ESCALATE, $why];
        }
        if (!$runtimeReady()) {
            return [self::REARM, $this->times->rearmAt($now)];
        }

        return [self::RETRY, null];
    }
}
