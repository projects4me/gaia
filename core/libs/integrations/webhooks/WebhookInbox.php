<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\WebhookEvent;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Stores verified webhook deliveries in integration_inbox (Integrations D-007, PP-009), once per connection and
 * delivery id: the unique index on (connectionId, deliveryId) makes a redelivery a no-op. It is one insert with no
 * behaviours, events or other writes, so the endpoint can acknowledge fast.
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
     * The longest delivery id and event type the columns hold.
     */
    public const MAX_DELIVERY_ID = 255;
    public const MAX_EVENT_TYPE = 100;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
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
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->db->fetchOne(
            'INSERT INTO integration_inbox (id, "connectionId", "workspaceId", "deliveryId", "eventType", payload,'
            . ' status, "receivedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, false)'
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
                self::RECEIVED,
                $now,
                $now,
                $now,
            ]
        );

        return is_array($row) && !empty($row['id']);
    }
}
