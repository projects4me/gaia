<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Records the run an event starts at a trigger node, once: the unique index
 * on (workflowId, eventId, triggerNodeId) of workflow_runs makes a second
 * start for the same event and trigger a no-op (Runtime D-005).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventRuns
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The connection of the caller's transaction.
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Records the run as running unless the event already started it.
     *
     * @param  array $run workflowId, workflowVersion, workflowVersionId, triggerNodeId, eventName, eventId,
     *                    entityType, entityId, projectId, parentRunId, chain, depth, inputs,
     *                    pins (optional; SubProcessPins), traceparent (optional; the trigger's trace),
     *                    actingUserId (optional; who the steps act as when not the workflow's owner, Workflows D-016),
     *                    replayOfRunId (optional; the run a replay re-runs, Workflows D-020)
     * @return string|null The new run's id; null when the event already started this workflow at this trigger.
     */
    public function start(array $run)
    {
        if (!isset($run['eventId']) || (string) $run['eventId'] === '') {
            throw new \InvalidArgumentException('A run started by an event needs the event id.');
        }
        $now = RunJournal::now();
        $id = create_guid();
        $row = $this->db->fetchOne(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "workflowVersionId", "triggerNodeId",'
            . ' "eventName", "eventId", "entityType", "entityId", "projectId", "parentRunId", chain, depth, status,'
            . ' inputs, pins, "actingUserId", "replayOfRunId", traceparent, "startedAt",'
            . ' "dateCreated", "dateModified", deleted, "lastSequence")'
            // The first step's sequence, 1, is handed out with the run (RunSequence).
            . ' VALUES (?, ?, CAST(? AS int), ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS int),'
            . ' ?, ?, ?, ?, ?, ?, ?, ?, ?, false, 1)'
            . ' ON CONFLICT ("workflowId", "eventId", "triggerNodeId") DO NOTHING'
            . ' RETURNING id',
            Enum::FETCH_ASSOC,
            [
                $id,
                (string) $run['workflowId'],
                (int) $run['workflowVersion'],
                (string) $run['workflowVersionId'],
                (string) $run['triggerNodeId'],
                self::textOrNull($run['eventName'] ?? null),
                (string) $run['eventId'],
                self::textOrNull($run['entityType'] ?? null),
                self::textOrNull($run['entityId'] ?? null),
                self::textOrNull($run['projectId'] ?? null),
                self::textOrNull($run['parentRunId'] ?? null),
                // A run no other run caused starts its own chain.
                self::textOrNull($run['chain'] ?? null) ?? $id,
                (int) ($run['depth'] ?? 0),
                RunStatus::RUNNING,
                json_encode($run['inputs'] ?? []),
                empty($run['pins']) ? null : json_encode($run['pins']),
                self::textOrNull($run['actingUserId'] ?? null),
                self::textOrNull($run['replayOfRunId'] ?? null),
                RunTrace::normalize($run['traceparent'] ?? null),
                $now,
                $now,
                $now,
            ]
        );

        return $row ? (string) $row['id'] : null;
    }

    /**
     * The run the event already started at the trigger node, if any.
     *
     * @param  string $workflowId
     * @param  string $eventId
     * @param  string $triggerNodeId
     * @return string|null
     */
    public function startedBy($workflowId, $eventId, $triggerNodeId)
    {
        $row = $this->db->fetchOne(
            'SELECT id FROM workflow_runs WHERE "workflowId" = ? AND "eventId" = ? AND "triggerNodeId" = ?',
            Enum::FETCH_ASSOC,
            [(string) $workflowId, (string) $eventId, (string) $triggerNodeId]
        );

        return $row ? (string) $row['id'] : null;
    }

    /**
     * @param  mixed $value
     * @return string|null
     */
    private static function textOrNull($value)
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
