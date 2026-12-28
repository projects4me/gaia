<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Runtime\DispatcherWake;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Stores verified webhook deliveries in integration_inbox (Integrations D-007, PP-009), with the remote record the
 * event names, if any (Integrations D-015), once per connection and delivery id: the unique index on
 * (connectionId, deliveryId) makes a redelivery a no-op. It is one insert with no
 * behaviours, events or other writes, so the endpoint can acknowledge fast; a stored delivery then wakes the
 * dispatcher lane (a NOTIFY, no write), which starts the integration flows listening to it (InboxDispatcher,
 * Workflows D-016).
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookInbox
{
    /**
     * A stored delivery no flow has picked up yet.
     */
    public const RECEIVED = 'received';

    /**
     * A delivery the dispatcher started at least one integration flow for (Workflows D-016).
     */
    public const PROCESSED = 'processed';

    /**
     * A delivery no Active integration flow listens to; the dispatcher leaves it (Workflows D-016).
     */
    public const IGNORED = 'ignored';

    /**
     * The longest delivery id and event type the columns hold.
     */
    public const MAX_DELIVERY_ID = 255;
    public const MAX_EVENT_TYPE = 100;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var DispatcherWake
     */
    private $wake;

    /**
     * @param AdapterInterface    $db
     * @param DispatcherWake|null $wake Wakes the dispatcher lane after a stored delivery.
     */
    public function __construct(AdapterInterface $db, ?DispatcherWake $wake = null)
    {
        $this->db = $db;
        $this->wake = $wake ?: new DispatcherWake();
    }

    /**
     * Store a delivery for a connection.
     * @param string $connectionId
     * @param string $workspaceId The connection's workspace
     * @param WebhookEvent $event
     * @return bool True when stored; false when the connection already has this delivery id
     */
    public function record(string $connectionId, string $workspaceId, WebhookEvent $event): bool
    {
        return $this->recordEach($connectionId, $workspaceId, [$event])[0];
    }

    /**
     * Store each event of a delivery on its own row (Integrations D-019), each once per connection and delivery id,
     * and wake the dispatcher once when any was stored. The inserts are not one transaction: a failure part way
     * leaves the rows before it, and the remote's redelivery stores the rest while the stored ones count as duplicates.
     * @param string $connectionId
     * @param string $workspaceId The connection's workspace
     * @param WebhookEvent[] $events A list
     * @return bool[] For each event, in order: true when stored; false when the connection already has its delivery id
     */
    public function recordEach(string $connectionId, string $workspaceId, array $events): array
    {
        $stored = [];
        try {
            foreach ($events as $event) {
                $stored[] = $this->insert($connectionId, $workspaceId, $event);
            }
        } finally {
            // Also when an insert fails part way: the rows before it are stored, and a redelivery that finds them
            // all duplicate would not wake the dispatcher for them.
            if (in_array(true, $stored, true)) {
                $this->wakeDispatcher();
            }
        }

        return $stored;
    }

    /**
     * @param string $connectionId
     * @param string $workspaceId
     * @param WebhookEvent $event
     * @return bool True when the row was inserted
     */
    private function insert(string $connectionId, string $workspaceId, WebhookEvent $event): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->db->fetchOne(
            'INSERT INTO integration_inbox (id, "connectionId", "workspaceId", "deliveryId", "eventType", payload,'
            . ' "remoteType", "remoteId", status, "receivedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, false)'
            . ' ON CONFLICT ("connectionId", "deliveryId") DO NOTHING'
            . ' RETURNING id',
            Enum::FETCH_ASSOC,
            [
                create_guid(),
                $connectionId,
                $workspaceId,
                $event->deliveryId(),
                $event->eventType(),
                json_encode($event->payload(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $event->remoteType(),
                $event->remoteId(),
                self::RECEIVED,
                $now,
                $now,
                $now,
            ]
        );

        return is_array($row) && !empty($row['id']);
    }

    /**
     * Tell the dispatcher lane a delivery is waiting (Workflows D-016). It fails open: the delivery is stored, and a
     * worker's clock tick runs the dispatcher lane anyway.
     *
     * @return void
     */
    private function wakeDispatcher(): void
    {
        try {
            $this->wake->notify($this->db);
        } catch (\Throwable $error) {
            // The tick picks the row up.
        }
    }
}
