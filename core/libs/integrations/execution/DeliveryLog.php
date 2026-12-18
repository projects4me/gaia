<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Phalcon\Db\Adapter\AdapterInterface;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Writes one row of integration_deliveries per connector call (Integrations D-006), on the caller's connection: the
 * table gateway of the read-only Integrationdelivery resource. The caller gives values already masked.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DeliveryLog
{
    /**
     * The columns a delivery is written with, besides id and createdAt.
     */
    private const COLUMNS = [
        'connectionId', 'jobId', 'stepId', 'attempt', 'operation', 'outcome', 'businessOutcome', 'errorClass', 'error',
        'httpStatus', 'remoteRequestId', 'responseExcerpt', 'durationMs',
    ];

    private AdapterInterface $db;

    /**
     * @param AdapterInterface $db
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $delivery Column => value, for the COLUMNS; a missing column is null
     * @return string The delivery's id
     */
    public function record(array $delivery): string
    {
        $id = create_guid();
        $values = [$id];
        foreach (self::COLUMNS as $column) {
            $values[] = $delivery[$column] ?? null;
        }
        $this->db->execute(
            'INSERT INTO integration_deliveries (id, "connectionId", "jobId", "stepId", attempt, operation, outcome,'
            . ' "businessOutcome", "errorClass", error, "httpStatus", "remoteRequestId", "responseExcerpt",'
            . ' "durationMs", "createdAt") VALUES (?, ?, ?, ?, CAST(? AS int), ?, ?, ?, ?, ?, CAST(? AS int), ?, ?,'
            . ' CAST(? AS int), (now() AT TIME ZONE \'UTC\'))',
            $values
        );

        return $id;
    }
}
