<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The workspace an event on a record belongs to: the record's own
 * `workspaceId`, the record itself when it is a workspace, otherwise the
 * workspace of the event's project.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventWorkspace
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The shared `db` connection.
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param  object      $record       The record the event is about.
     * @param  string      $resourceType The record's model name, e.g. `Issue`.
     * @param  string|null $projectId    The event's project, if it has one.
     * @return string|null The workspace id, or null when none can be told.
     */
    public function resolve($record, string $resourceType, ?string $projectId): ?string
    {
        if (isset($record->workspaceId) && is_string($record->workspaceId) && $record->workspaceId !== '') {
            return $record->workspaceId;
        }
        if ($resourceType === 'Workspace' && isset($record->id) && (string) $record->id !== '') {
            return (string) $record->id;
        }
        if ($projectId === null) {
            return null;
        }

        $row = $this->db->fetchOne(
            'SELECT "workspaceId" FROM projects WHERE id = ?',
            Enum::FETCH_ASSOC,
            [$projectId]
        );

        return is_array($row) && !empty($row['workspaceId']) ? (string) $row['workspaceId'] : null;
    }
}
