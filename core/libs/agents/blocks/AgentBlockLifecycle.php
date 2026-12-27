<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;

/**
 * The status changes of an agent block and the event each one writes (Agent runtime D-001). Any status that is not
 * resolved may move to any other; resolved is final. Moving to open writes `blocked` (blocked again), retrying
 * `retried`, escalated `escalated` and resolved `resolved`; retry_due only schedules a retry and writes no event.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockLifecycle
{
    private const EVENTS = [
        V::STATUS_OPEN => V::EVENT_BLOCKED,
        V::STATUS_RETRYING => V::EVENT_RETRIED,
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
     * The kind of event a move to the status writes, or null when it writes none.
     *
     * @param  string $to
     * @return string|null
     */
    public function eventKind(string $to): ?string
    {
        return self::EVENTS[$to] ?? null;
    }
}
