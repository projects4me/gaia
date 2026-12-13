<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Events\EventRegistry;
use Gaia\Libraries\Telemetry\CurrentTrace;
use Phalcon\Db\Adapter\AdapterInterface;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Appends one event to the outbox inside the caller's open transaction
 * (durable runtime, PP-001), and wakes the dispatcher with
 * `NOTIFY p4m_jobs, 'dispatcher'`, which Postgres delivers only when that
 * transaction commits. It never begins, commits or rolls back a transaction:
 * the row and the notification live or die with the caller's write.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OutboxWriter
{
    /**
     * The Postgres channel the runtime's workers listen on.
     */
    public const CHANNEL = 'p4m_jobs';

    /**
     * The notification payload that wakes the dispatcher lane.
     */
    public const DISPATCHER = 'dispatcher';

    /**
     * The longest id (a GUID) the outbox's id columns hold.
     */
    private const ID_LENGTH = 36;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var EventRegistry
     */
    private $registry;

    /**
     * @var EventWorkspace
     */
    private $workspaces;

    /**
     * @var callable(): ?string
     */
    private $traceparent;

    /**
     * @param AdapterInterface|null $db          The connection the caller's transaction is on; the shared `db` by default.
     * @param EventRegistry|null    $registry    The event names; app/metadata/events.php by default.
     * @param EventWorkspace|null   $workspaces  Tells the event's workspace.
     * @param callable|null         $traceparent Returns the request's traceparent or null; the telemetry layer's by default.
     */
    public function __construct(
        ?AdapterInterface $db = null,
        ?EventRegistry $registry = null,
        ?EventWorkspace $workspaces = null,
        ?callable $traceparent = null
    ) {
        $this->db = $db ?? \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->registry = $registry ?? new EventRegistry();
        $this->workspaces = $workspaces ?? new EventWorkspace($this->db);
        $this->traceparent = $traceparent ?? static function () {
            $context = CurrentTrace::get();
            return $context === null ? null : $context->traceparent();
        };
    }

    /**
     * Append one event row.
     *
     * @param  string      $eventName A name in app/metadata/events.php.
     * @param  object      $record    The record the event is about (a model with an `id`).
     * @param  array       $payload   The event snapshot (TriggerPayload's shape); its `eventId` is kept when set.
     * @param  EventOrigin $origin    Who caused the event.
     * @return string The outbox row's event id. Appending an event id that is
     *                already in the outbox writes nothing and wakes no one, so a
     *                retried append is harmless.
     * @throws \InvalidArgumentException when the event name is unknown, the record has no id,
     *                                   the payload's eventId is not a non-empty id, the payload
     *                                   and the record name different projects, or a value is too
     *                                   long for its column
     * @throws \LogicException           when the caller has no open transaction
     * @throws \JsonException            when the payload cannot be encoded
     */
    public function append(string $eventName, $record, array $payload, EventOrigin $origin): string
    {
        if (!$this->registry->has($eventName)) {
            throw new \InvalidArgumentException("Unknown event '{$eventName}': it is not in app/metadata/events.php.");
        }
        if (!is_object($record) || !isset($record->id) || (string) $record->id === '') {
            throw new \InvalidArgumentException('An outbox event needs a saved record.');
        }
        if (!$this->db->isUnderTransaction()) {
            throw new \LogicException('OutboxWriter appends inside the caller\'s open transaction only.');
        }

        $eventId = $this->eventId($payload);
        $payload['eventId'] = $eventId;
        $resourceType = (new \ReflectionClass($record))->getShortName();
        $resourceId = (string) $record->id;
        $projectId = $this->projectId($payload, $record);
        $this->assertFits('resourceType', $resourceType, 50);
        $this->assertFits('resourceId', $resourceId, self::ID_LENGTH);
        $this->assertFits('projectId', (string) $projectId, self::ID_LENGTH);
        $workspaceId = $this->workspaces->resolve($record, $resourceType, $projectId);
        $this->assertFits('workspaceId', (string) $workspaceId, self::ID_LENGTH);
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", "workspaceId", "projectId", "resourceType", "resourceId",'
            . ' payload, origin, traceparent, "createdAt", "dispatchedAt")'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)'
            . ' ON CONFLICT ("eventId") DO NOTHING',
            [
                create_guid(),
                $eventId,
                $eventName,
                $workspaceId,
                $projectId,
                $resourceType,
                $resourceId,
                json_encode($payload, $flags),
                json_encode($origin->toArray(), $flags),
                $this->traceparent(),
                (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
            ]
        );
        if ($this->db->affectedRows() > 0) {
            $this->db->execute('NOTIFY ' . self::CHANNEL . ", '" . self::DISPATCHER . "'");
        }

        return $eventId;
    }

    /**
     * The request's traceparent, or null. Tracing is a side concern: a
     * failing or malformed trace never fails the caller's write.
     *
     * @return string|null
     */
    private function traceparent(): ?string
    {
        try {
            $traceparent = ($this->traceparent)();
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($traceparent) && $traceparent !== '' && strlen($traceparent) <= 55 ? $traceparent : null;
    }

    /**
     * Refuse a value its column cannot hold, before the INSERT would abort
     * the caller's transaction.
     *
     * @param  string $column
     * @param  string $value
     * @param  int    $length
     * @return void
     * @throws \InvalidArgumentException
     */
    private function assertFits(string $column, string $value, int $length): void
    {
        if (strlen($value) > $length) {
            throw new \InvalidArgumentException("The outbox {$column} is longer than {$length} characters.");
        }
    }

    /**
     * The payload's event id, or a new one when the payload has none. A
     * supplied id is the dispatcher's idempotency key, so a malformed one is
     * refused rather than replaced.
     *
     * @param  array $payload
     * @return string
     * @throws \InvalidArgumentException
     */
    private function eventId(array $payload): string
    {
        if (!array_key_exists('eventId', $payload) || $payload['eventId'] === null) {
            return create_guid();
        }
        $eventId = $payload['eventId'];
        if (!is_string($eventId) || trim($eventId) === '' || trim($eventId) !== $eventId) {
            throw new \InvalidArgumentException('The payload eventId must be a non-empty id without surrounding spaces.');
        }
        $this->assertFits('eventId', $eventId, self::ID_LENGTH);

        return $eventId;
    }

    /**
     * The event's project: the payload's, else the record's. A user or
     * service scope (`user:<id>`) is not a project.
     *
     * @param  array  $payload
     * @param  object $record
     * @return string|null
     * @throws \InvalidArgumentException when the payload and the record name different projects
     */
    private function projectId(array $payload, $record): ?string
    {
        $fromPayload = $this->asProjectId($payload['projectId'] ?? null);
        $fromRecord = $this->asProjectId($record->projectId ?? null);
        if ($fromPayload !== null && $fromRecord !== null && $fromPayload !== $fromRecord) {
            throw new \InvalidArgumentException('The payload and the record name different projects.');
        }

        return $fromPayload ?? $fromRecord;
    }

    /**
     * @param  mixed $candidate
     * @return string|null The candidate when it is a project id, not a scope like `user:<id>`.
     */
    private function asProjectId($candidate): ?string
    {
        return is_string($candidate) && $candidate !== '' && strpos($candidate, ':') === false ? $candidate : null;
    }
}
