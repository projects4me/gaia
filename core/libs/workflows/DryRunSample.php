<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\IntegrationPayload;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The trigger payload a dry run (WorkflowDryRun) starts from, built from its sample: a record (the payload the
 * trigger's event would carry for it, TestRunPayload, with only the fields the user may read), or an event recorded in
 * the outbox (its payload as the dispatcher hands it to a run, EventRunStarter). Nothing is written. The caller checks
 * that the user may see the record or the event's project.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunSample
{
    /**
     * @var TestRunPayload
     */
    private $records;

    /**
     * @var AdapterInterface|null Gaia's shared `db` when null.
     */
    private $db;

    /**
     * @param TestRunPayload        $records Builds a record's payload.
     * @param AdapterInterface|null $db      Reads the outbox.
     */
    public function __construct(TestRunPayload $records, ?AdapterInterface $db = null)
    {
        $this->records = $records;
        $this->db = $db;
    }

    /**
     * The payload of the trigger's event for a record, or of a schedule firing.
     *
     * @param  array       $trigger    The trigger node: kind and config.
     * @param  string|null $entityType
     * @param  string|null $entityId
     * @param  array       $changes    Field => {before, after}, for update events.
     * @param  string|null $projectId  For a schedule, the project it is about.
     * @return array
     * @throws DryRunRefusal When the record does not exist or the trigger is not about it.
     */
    public function record(array $trigger, $entityType, $entityId, array $changes = [], $projectId = null)
    {
        try {
            return $this->records->build($trigger, $entityType, $entityId, $changes, $projectId);
        } catch (TestRunRefusal $refusal) {
            throw new DryRunRefusal($refusal->getMessage(), $refusal->getCode());
        }
    }

    /**
     * The payload of an event recorded in the outbox, as a run it started would read it.
     *
     * @param  array       $trigger The trigger node: its kind must be the event's name.
     * @param  string      $eventId The event's id (outbox `eventId`).
     * @param  string|null $kind    The workflow's kind: an integration flow reads the event's
     *                              integration view (Integrations D-002); null reads as business.
     * @return array
     * @throws DryRunRefusal When there is no such event or the trigger does not start on it.
     */
    public function outboxEvent(array $trigger, $eventId, ?string $kind = null)
    {
        $event = $this->db()->fetchOne(
            'SELECT "eventId", "eventName", "projectId", payload FROM outbox WHERE "eventId" = ?',
            Enum::FETCH_ASSOC,
            [(string) $eventId]
        );
        if (!$event) {
            throw new DryRunRefusal("Event {$eventId} is not in the outbox.", 404);
        }
        if ($event['eventName'] !== $trigger['kind']) {
            throw new DryRunRefusal("The trigger {$trigger['kind']} does not start on {$event['eventName']} events.", 422);
        }
        $payload = json_decode((string) $event['payload'], true);
        $payload = is_array($payload) ? $payload : [];
        $payload['eventName'] = (string) $event['eventName'];
        $payload['eventId'] = (string) $event['eventId'];
        if (!isset($payload['projectId']) || $payload['projectId'] === '') {
            $payload['projectId'] = $event['projectId'];
        }

        return (new IntegrationPayload())->inputsFor($payload, WorkflowKind::isIntegrationFlow($kind));
    }

    /**
     * @return AdapterInterface
     */
    private function db()
    {
        if ($this->db === null) {
            $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        }

        return $this->db;
    }
}
