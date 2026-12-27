<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * The values an agent block and an agent event may take (Agent runtime D-001): the step the agent was on, the class
 * of the block, its status and resolution, and the kinds of event.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class AgentBlockVocabulary
{
    /**
     * The step of the agent's work the block stopped.
     */
    public const STEPS = ['implement', 'ci_fix', 'conflict_fix', 'review_fix', 'other'];

    /**
     * The class of a block: sent by the runtime or given by BlockClassifier on the report (Agent runtime D-002).
     */
    public const CLASSES = ['contention', 'service_down', 'broken', 'other'];

    public const STATUS_OPEN = 'open';
    public const STATUS_RETRY_DUE = 'retry_due';
    public const STATUS_RETRYING = 'retrying';
    public const STATUS_ESCALATED = 'escalated';
    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_RETRY_DUE,
        self::STATUS_RETRYING,
        self::STATUS_ESCALATED,
        self::STATUS_RESOLVED,
    ];

    /**
     * The statuses of a block being retried: Gaia set it retry_due (Agent runtime D-004) and the runtime may move it to
     * retrying while the retry runs.
     */
    public const RETRY_STATUSES = [self::STATUS_RETRY_DUE, self::STATUS_RETRYING];

    public const RESOLUTION_RETRIED_OK = 'retried_ok';

    public const RESOLUTION_FIXED_BY_ISSUE = 'fixed_by_issue';

    public const RESOLUTIONS = [self::RESOLUTION_RETRIED_OK, self::RESOLUTION_FIXED_BY_ISSUE, 'person', 'cancelled'];

    public const EVENT_BLOCKED = 'blocked';
    public const EVENT_RETRIED = 'retried';
    public const EVENT_HANDED_OFF = 'handed_off';
    public const EVENT_ESCALATED = 'escalated';
    public const EVENT_RESOLVED = 'resolved';

    public const EVENT_KINDS = [
        self::EVENT_BLOCKED,
        self::EVENT_RETRIED,
        self::EVENT_HANDED_OFF,
        self::EVENT_ESCALATED,
        self::EVENT_RESOLVED,
    ];

    /**
     * The only kind a runtime posts as an event of its own; the others follow a block's status changes.
     */
    public const REPORTED_EVENT_KINDS = [self::EVENT_HANDED_OFF];

    private function __construct()
    {
    }
}
