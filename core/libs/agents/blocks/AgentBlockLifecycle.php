<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;

/**
 * The status changes of an agent block and the event each one writes (Agent runtime D-001, D-004). Any status that is
 * not resolved may move to any other; resolved is final. Moving to open writes `blocked` (blocked again), escalated
 * `escalated` and resolved `resolved`. A retry starts when the block enters retry_due or retrying from any other
 * status: that move counts the retry and writes `retried`; moving between retry_due and retrying (the runtime taking
 * up the retry Gaia asked for) is the same retry and writes nothing.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockLifecycle
{
    private const EVENTS = [
        V::STATUS_OPEN => V::EVENT_BLOCKED,
        V::STATUS_ESCALATED => V::EVENT_ESCALATED,
        V::STATUS_RESOLVED => V::EVENT_RESOLVED,
    ];

    /**
     * Whether a block may move from one status to another.
     *
     * @param  string $from
     * @param  string $to
     * @return bool
     */
    public function canMove(string $from, string $to): bool
    {
        return $from !== $to
            && in_array($from, V::STATUSES, true)
            && in_array($to, V::STATUSES, true)
            && $from !== V::STATUS_RESOLVED;
    }

    /**
     * Whether the move starts a retry, which counts one more retry.
     *
     * @param  string $from
     * @param  string $to
     * @return bool
     */
    public function startsRetry(string $from, string $to): bool
    {
        return in_array($to, V::RETRY_STATUSES, true) && !in_array($from, V::RETRY_STATUSES, true);
    }

    /**
     * The kind of event a move writes, or null when it writes none.
     *
     * @param  string $from
     * @param  string $to
     * @return string|null
     */
    public function eventKind(string $from, string $to): ?string
    {
        if ($from === $to) {
            return null;
        }
        if (in_array($to, V::RETRY_STATUSES, true)) {
            return $this->startsRetry($from, $to) ? V::EVENT_RETRIED : null;
        }

        return self::EVENTS[$to] ?? null;
    }
}
