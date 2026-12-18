<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Tells a connection's admins that the system disabled it (Integrations D-009): one system notification, to the
 * connection's owner and the workspace's manager, naming the connection and its last error. It is written on the
 * caller's connection, so it joins the transaction of the failure that disabled the connection, and it is the
 * system's: the service user of the connection is its author.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionDisabledNotice
{
    public const RELATED_TO = 'integrationconnection';

    private const MAX_ERROR_CHARS = 300;

    private AdapterInterface $db;

    /**
     * @param AdapterInterface $db The caller's connection
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param string      $connectionId
     * @param int         $failures  The consecutive failures that disabled it
     * @param string|null $lastError Already masked, as the delivery keeps it
     * @return int How many users were notified
     */
    public function send(string $connectionId, int $failures, ?string $lastError): int
    {
        $row = $this->db->fetchOne(
            'SELECT c.name, c."workspaceId", c."ownerId", c."serviceUserId", w."managerId"'
            . ' FROM integration_connections c LEFT JOIN workspaces w ON w.id = c."workspaceId" AND w.deleted = false'
            . ' WHERE c.id = ?',
            Enum::FETCH_ASSOC,
            [$connectionId]
        );
        if (!$row) {
            return 0;
        }
        $recipients = array_values(array_unique(array_filter([(string) $row['ownerId'], (string) $row['managerId']])));
        if ($recipients === []) {
            return 0;
        }
        $error = $lastError === null ? '' : mb_substr($lastError, 0, self::MAX_ERROR_CHARS);
        $author = (string) ($row['serviceUserId'] ?: $recipients[0]);
        $notification = create_guid();
        $description = "Integration connection {$row['name']} was disabled after {$failures} consecutive failures."
            . ($error === '' ? '' : " Last error: {$error}")
            . ' It runs again once it is set active after a successful test.';
        $this->insert('system_notifications', [
            'id' => $notification,
            'description' => $description,
            'context' => json_encode([
                'relatedTo' => self::RELATED_TO,
                'connectionId' => $connectionId,
                'connectionName' => $row['name'],
                'workspaceId' => $row['workspaceId'],
                'failures' => $failures,
                'lastError' => $error,
            ]),
            'relatedTo' => self::RELATED_TO,
            'relatedId' => $connectionId,
        ], $author);
        foreach ($recipients as $userId) {
            $this->insert('system_notification_recipients', [
                'id' => create_guid(),
                'systemNotificationId' => $notification,
                'userId' => $userId,
                'isRead' => 0,
            ], $author);
        }

        return count($recipients);
    }

    /**
     * @param string $table
     * @param array  $values  Column => value
     * @param string $author  The user recorded as creator and modifier
     * @return void
     */
    private function insert(string $table, array $values, string $author): void
    {
        $values += [
            'createdUser' => $author,
            'createdUserName' => 'Integrations',
            'modifiedUser' => $author,
            'modifiedUserName' => 'Integrations',
        ];
        $columns = array_map(fn ($column) => '"' . $column . '"', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $now = '(now() AT TIME ZONE \'UTC\')';
        $this->db->execute(
            'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ', "dateCreated", "dateModified")'
            . ' VALUES (' . $marks . ', ' . $now . ', ' . $now . ')',
            array_values($values)
        );
    }
}
