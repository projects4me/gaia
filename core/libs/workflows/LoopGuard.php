<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\EventOrigin;

/**
 * Keeps workflow cascades in bounds (Workflows D-003). The events of the
 * records a run changes have the run as their origin (its id, the chain of
 * runs that led to it and the depth; see origin()); the dispatcher hands a
 * run they start `workflowRun` in its payload: the causing run, the runs of
 * the chain (oldest first, so the first is the chain's root), the workflow
 * of each of them and the depth (OriginRunChain). A run another run caused
 * starts only when its workflow allows triggers from workflows, appears in
 * the chain no more often than its self-trigger limit, and nests no deeper
 * than the configured depth (CascadeLimits). A run a person or a schedule
 * started is never refused here.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoopGuard
{
    /**
     * The payload key that carries the run an event came from.
     */
    public const KEY = 'workflowRun';

    /**
     * Refused: the workflow does not allow triggers from workflows.
     */
    public const CASCADE_DISABLED = 'cascade_disabled';

    /**
     * Refused: the workflow is already in the chain as often as its self-trigger limit allows.
     */
    public const SELF_TRIGGER = 'self_trigger';

    /**
     * Refused: the run would nest deeper than the configured depth.
     */
    public const DEPTH = 'depth';

    /**
     * Refused: the chain already created its budget of runs within the window (ChainBudget).
     */
    public const CHAIN_BUDGET = 'chain_budget';

    /**
     * @var int
     */
    private $maxDepth;

    /**
     * @param int|null $maxDepth How deep runs may nest; the configured depth (CascadeLimits) when null.
     */
    public function __construct($maxDepth = null)
    {
        $this->maxDepth = $maxDepth === null ? CascadeLimits::maxDepth() : CascadeLimits::capped($maxDepth);
    }

    /**
     * Why the workflow must not start for this event (CASCADE_DISABLED,
     * SELF_TRIGGER or DEPTH), or null when it may.
     *
     * @param  array $workflow id, allowWorkflowTriggers and selfTriggerLimit (WorkflowGraphReader::workflow).
     * @param  array $payload
     * @return string|null
     */
    public function refusal(array $workflow, array $payload)
    {
        if (!self::causedByRun($payload)) {
            return null;
        }
        if (empty($workflow['allowWorkflowTriggers'])) {
            return self::CASCADE_DISABLED;
        }
        $times = count(array_keys(self::workflowIds($payload), (string) $workflow['id'], true));
        if ($times > (int) ($workflow['selfTriggerLimit'] ?? 0)) {
            return self::SELF_TRIGGER;
        }
        if (self::depth($payload) > $this->maxDepth) {
            return self::DEPTH;
        }

        return null;
    }

    /**
     * The log context of a refusal: the reason, the workflow and the chain's root run.
     *
     * @param  string $refusal
     * @param  string $workflowId
     * @param  array  $payload
     * @return array
     */
    public static function refusalContext($refusal, $workflowId, array $payload)
    {
        return ['reason' => $refusal, 'workflowId' => (string) $workflowId, 'chain' => self::root($payload)];
    }

    /**
     * The origin of the events of a run's changes: the run, the runs that led
     * to it (oldest first) and the depth a run they start would have. The
     * dispatcher turns it back into the KEY entry (OriginRunChain).
     *
     * @param  RunContext $context
     * @return EventOrigin
     */
    public function origin(RunContext $context)
    {
        return new EventOrigin(
            EventOrigin::TYPE_RUN,
            $context->runId,
            self::chain($context->payload),
            self::depth($context->payload) + 1
        );
    }

    /**
     * The runs that led to the run of the payload, oldest first, ending with
     * the run whose change caused its event.
     *
     * @param  array $payload
     * @return string[]
     */
    public static function chain(array $payload)
    {
        $chain = isset($payload[self::KEY]['chain']) && is_array($payload[self::KEY]['chain'])
            ? array_map('strval', $payload[self::KEY]['chain'])
            : [];
        $parent = self::parentRunId($payload);
        if ($parent !== null && $parent !== '' && !in_array($parent, $chain, true)) {
            $chain[] = $parent;
        }

        return array_values(array_filter($chain, 'strlen'));
    }

    /**
     * The chain a run of the payload belongs to: the root run of the runs
     * that led to it, or null when no run did (the run starts its own chain).
     *
     * @param  array $payload
     * @return string|null
     */
    public static function root(array $payload)
    {
        $chain = self::chain($payload);

        return $chain === [] ? null : $chain[0];
    }

    /**
     * Whether a run's change caused the event.
     *
     * @param  array $payload
     * @return bool
     */
    private static function causedByRun(array $payload)
    {
        return !empty($payload[self::KEY]) && is_array($payload[self::KEY]);
    }

    /**
     * The run whose change caused the event, if any.
     *
     * @param  array $payload
     * @return string|null
     */
    public static function parentRunId(array $payload)
    {
        return isset($payload[self::KEY]['id']) ? (string) $payload[self::KEY]['id'] : null;
    }

    /**
     * @param  array $payload
     * @return int
     */
    public static function depth(array $payload)
    {
        return isset($payload[self::KEY]['depth']) ? (int) $payload[self::KEY]['depth'] : 0;
    }

    /**
     * The workflow of each run in the chain, so a workflow appears once per run of it.
     *
     * @param  array $payload
     * @return string[]
     */
    private static function workflowIds(array $payload)
    {
        $ids = isset($payload[self::KEY]['workflowIds']) ? $payload[self::KEY]['workflowIds'] : [];

        return is_array($ids) ? array_map('strval', $ids) : [];
    }
}
