<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Clock\Schedules;
use Gaia\Libraries\Runtime\EventOrigin;
use Gaia\Libraries\Runtime\OutboxWriter;
use Gaia\MVC\Models\Workflownode;

/**
 * Raises one slot of a workflow schedule trigger (Clock D-005), inside the `workflow.schedule.start` job's
 * transaction: one `schedule` outbox row per project of the workflow's scope, about the trigger node, with the payload
 * TriggerPayload::forSchedule builds and an event id derived from the node, slot and project, so a repeated job writes
 * nothing new. The dispatcher lane starts the runs, from that node only. A node that is gone or whose workflow is no
 * longer Active raises nothing and its schedule is disabled.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleTriggerEvents
{
    /**
     * @var OutboxWriter
     */
    private $outbox;

    /**
     * @var Schedules
     */
    private $schedules;

    /**
     * @var ActiveTriggerNodes
     */
    private $nodes;

    /**
     * @var TriggerPayload
     */
    private $payloads;

    /**
     * @param OutboxWriter            $outbox    On the job's connection
     * @param Schedules               $schedules On the job's connection
     * @param ActiveTriggerNodes|null $nodes
     * @param TriggerPayload|null     $payloads
     */
    public function __construct(
        OutboxWriter $outbox,
        Schedules $schedules,
        ?ActiveTriggerNodes $nodes = null,
        ?TriggerPayload $payloads = null
    ) {
        $this->outbox = $outbox;
        $this->schedules = $schedules;
        $this->nodes = $nodes ?? new ActiveTriggerNodes();
        $this->payloads = $payloads ?? new TriggerPayload();
    }

    /**
     * @param  string             $workflowId
     * @param  string             $nodeId
     * @param  \DateTimeImmutable $slot The slot the schedule fired for
     * @return string[] The event ids, one per project of the scope; none when the trigger is no longer live
     * @throws \LogicException When no transaction is open
     */
    public function raise(string $workflowId, string $nodeId, \DateTimeImmutable $slot): array
    {
        $node = $this->node($workflowId, $nodeId);
        $record = $node === null ? null : Workflownode::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $nodeId],
        ]);
        if (!$record) {
            $this->disable(WorkflowSchedules::name($workflowId, $nodeId));
            return [];
        }

        $origin = EventOrigin::schedule(WorkflowSchedules::name($workflowId, $nodeId));
        $cron = (string) ($node['config']['cron'] ?? '');
        $eventIds = [];
        foreach ($node['scope'] as $projectId) {
            $payload = $this->payloads->forSchedule(self::eventId($nodeId, $slot, $projectId), $cron, $slot, $projectId);
            $eventIds[] = $this->outbox->append(TriggerEventCatalog::SCHEDULE, $record, $payload, $origin);
        }

        return $eventIds;
    }

    /**
     * The event id of a node's slot for a project: the same inputs always give the same id, shaped like a GUID.
     *
     * @param  string             $nodeId
     * @param  \DateTimeImmutable $slot
     * @param  string             $projectId
     * @return string
     */
    public static function eventId(string $nodeId, \DateTimeImmutable $slot, string $projectId): string
    {
        $hash = md5('schedule:' . $nodeId . ':' . $slot->getTimestamp() . ':' . $projectId);

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-'
            . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    /**
     * @param  string $workflowId
     * @param  string $nodeId
     * @return array|null The live schedule trigger node of an Active workflow (see ActiveTriggerNodes::ofKind)
     */
    private function node(string $workflowId, string $nodeId): ?array
    {
        foreach ($this->nodes->ofKind(TriggerEventCatalog::SCHEDULE, $workflowId) as $node) {
            if ($node['nodeId'] === $nodeId) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Disable the schedule of a trigger that is no longer live; one already gone is left alone.
     *
     * @param  string $name
     * @return void
     */
    private function disable(string $name): void
    {
        try {
            $this->schedules->disable($name);
        } catch (\InvalidArgumentException $e) {
            // No schedule has the name: nothing to stop.
        }
    }
}
