<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Reads the cost profiles CostProfiler writes (Runtime D-018): one row per subject, the latest nightly run's.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CostProfiles
{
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
     * The p95 duration of a connector operation's calls.
     *
     * @param  string $connectorKey
     * @param  string $operation
     * @return float|null Milliseconds; null when the operation has no profile (too few calls)
     */
    public function operationP95DurationMs(string $connectorKey, string $operation): ?float
    {
        $row = $this->db->fetchOne(
            'SELECT "p95DurationMs" FROM cost_profiles WHERE "subjectType" = ? AND "subjectKey" = ?',
            Enum::FETCH_ASSOC,
            [CostProfiler::SUBJECT_OPERATION, CostProfiler::operationKey($connectorKey, $operation)]
        );

        return $row && $row['p95DurationMs'] !== null ? (float) $row['p95DurationMs'] : null;
    }
}
