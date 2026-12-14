<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The runtime's overdue expectations, read from the view `runtime_overdue` (Clock D-003): how many late promises
 * there are of each kind. Every kind is in the result, with 0 when nothing of it is late.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OverdueExpectations
{
    public const SCHEDULE_FIRE = 'schedule.fire';
    public const TIMER_FIRE = 'timer.fire';
    public const JOB_LEASE = 'job.lease';
    public const CLOCK_TICK = 'clock.tick';
    public const WORKER_HEARTBEAT = 'worker.heartbeat';

    public const KINDS = [
        self::SCHEDULE_FIRE,
        self::TIMER_FIRE,
        self::JOB_LEASE,
        self::CLOCK_TICK,
        self::WORKER_HEARTBEAT,
    ];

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
     * @return int[] The number of overdue expectations by kind
     */
    public function counts(): array
    {
        $counts = array_fill_keys(self::KINDS, 0);
        $rows = $this->db->fetchAll(
            'SELECT kind, COUNT(*) AS overdue FROM runtime_overdue GROUP BY kind',
            Enum::FETCH_ASSOC
        );
        foreach ($rows as $row) {
            $counts[$row['kind']] = (int) $row['overdue'];
        }

        return $counts;
    }
}
