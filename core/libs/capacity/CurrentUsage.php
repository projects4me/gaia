<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The load the lanes carry now (Capacity D-001): the worker-seconds the job attempts that started in the last 24
 * hours took, by their job's lane, as an average per hour.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CurrentUsage
{
    /**
     * The hours of attempts read.
     */
    public const WINDOW_HOURS = 24;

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
     * @param \DateTimeImmutable $now
     * @return array<string, float> Worker-seconds per hour by lane; lanes with no attempts are left out
     */
    public function secondsPerHour(\DateTimeImmutable $now): array
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $rows = $this->db->fetchAll(
            'SELECT job.lane, SUM(attempt."durationMs") AS ms FROM job_attempts attempt'
            . ' JOIN jobs job ON job.id = attempt."jobId"'
            . ' WHERE attempt."startedAt" >= CAST(? AS timestamp) AND attempt."startedAt" < CAST(? AS timestamp)'
            . ' AND attempt."durationMs" IS NOT NULL GROUP BY job.lane',
            Enum::FETCH_ASSOC,
            [$utc->modify('-' . self::WINDOW_HOURS . ' hours')->format('Y-m-d H:i:s'), $utc->format('Y-m-d H:i:s')]
        );
        $usage = [];
        foreach ($rows as $row) {
            $usage[(string) $row['lane']] = (float) $row['ms'] / 1000 / self::WINDOW_HOURS;
        }

        return $usage;
    }
}
