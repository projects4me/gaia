<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Workflows\ConnectorOperations;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The calls per hour a connection's connector declares in its rate limit (`ConnectorLimits::rateLimit`, agaia-5820),
 * for comparing a workflow's calls at the peak hour with (Capacity D-001).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorQuotas
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var ConnectorOperations
     */
    private $operations;

    /**
     * @param AdapterInterface $db
     * @param ConnectorOperations|null $operations Finds the connection's connector class
     */
    public function __construct(AdapterInterface $db, ?ConnectorOperations $operations = null)
    {
        $this->db = $db;
        $this->operations = $operations ?: new ConnectorOperations();
    }

    /**
     * @param string $connectionId
     * @return float|null Calls per hour; null when the connection is gone, its connector unknown or it declares no limit
     */
    public function callsPerHour(string $connectionId): ?float
    {
        $row = $this->db->fetchOne(
            'SELECT "connectorKey", "connectorVersion" FROM integration_connections WHERE id = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$connectionId]
        );
        if (!$row) {
            return null;
        }
        $connector = $this->operations->connector([
            'id' => $connectionId,
            'connectorKey' => (string) $row['connectorKey'],
            'connectorVersion' => (string) $row['connectorVersion'],
        ]);
        $limit = $connector === null ? null : $connector->limits()->rateLimit();

        return $limit === null ? null : $limit->refillPerSecond() * 3600;
    }
}
