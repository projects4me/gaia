<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\EventOrigin;

/**
 * Keeps workflows from triggering themselves. The events of the records a
 * run changes have the run as their origin (its id, the chain of runs that
 * led to it and the depth; see origin()); the dispatcher hands a run they
 * start `workflowRun` in its payload: the causing run, the runs of the chain,
 * the workflows of all of them and the depth (OriginRunChain). A workflow
 * already in that chain does not start again, and no run starts deeper than
 * MAX_DEPTH.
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
     * How deep runs started by other runs may nest; a run started by a
     * person or a schedule has depth 0.
     */
    public const MAX_DEPTH = 3;

    /**
     * Why the workflow must not start for this event, or null when it may.
     *
     * @param  string $workflowId
     * @param  array  $payload
     * @return string|null
     */
    public function refusal($workflowId, array $payload)
    {
        if (in_array((string) $workflowId, self::workflowIds($payload), true)) {
            return "workflow {$workflowId} changed this record itself";
        }
        if (self::depth($payload) > self::MAX_DEPTH) {
            return 'runs nest deeper than ' . self::MAX_DEPTH;
        }

        return null;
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
     * @param  array $payload
     * @return string[]
     */
    private static function workflowIds(array $payload)
    {
        $ids = isset($payload[self::KEY]['workflowIds']) ? $payload[self::KEY]['workflowIds'] : [];

        return is_array($ids) ? array_map('strval', $ids) : [];
    }
}
