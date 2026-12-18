<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Runtime\CoreLoadReader;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The measurements a capacity calibration takes on the database (Runtime D-016): the write rate, how the probe jobs
 * ran per lane, the live workers per lane and the connection pool.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityMeasurements
{
    /**
     * How many rows the write benchmark inserts.
     */
    public const WRITE_ROWS = 5000;

    /**
     * The savepoint the write benchmark rolls back to when it runs inside a transaction.
     */
    private const SAVEPOINT = 'capacity_calibration_writes';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var int
     */
    private $writeRows;

    /**
     * @param AdapterInterface $db
     * @param int $writeRows How many rows the write benchmark inserts (tests use fewer)
     */
    public function __construct(AdapterInterface $db, int $writeRows = self::WRITE_ROWS)
    {
        $this->db = $db;
        $this->writeRows = max(1, $writeRows);
    }

    /**
     * Insert the rows one statement at a time into a temporary table, in one transaction that is rolled back (a
     * savepoint when the caller's transaction is open), and return the rate per hour.
     *
     * @return int Rows written per hour
     * @throws \Throwable What the database threw, after rolling the writes back
     */
    public function dbWritesPerHour(): int
    {
        $nested = $this->db->isUnderTransaction();
        if ($nested) {
            $this->db->execute('SAVEPOINT ' . self::SAVEPOINT);
        } else {
            $this->db->begin();
        }
        try {
            $this->db->execute(
                'CREATE TEMPORARY TABLE capacity_calibration_writes'
                . ' (id integer NOT NULL, value varchar(36) NOT NULL, "writtenAt" timestamp NOT NULL) ON COMMIT DROP'
            );
            $started = hrtime(true);
            for ($row = 1; $row <= $this->writeRows; $row++) {
                $this->db->execute(
                    'INSERT INTO capacity_calibration_writes (id, value, "writtenAt") VALUES (CAST(? AS int), ?,'
                    . ' (now() AT TIME ZONE \'UTC\'))',
                    [$row, md5((string) $row)]
                );
            }
            $seconds = max((hrtime(true) - $started) / 1e9, 1e-6);
        } finally {
            if ($nested) {
                $this->db->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            } elseif ($this->db->isUnderTransaction()) {
                $this->db->rollback();
            }
        }

        return (int) round($this->writeRows / $seconds * 3600);
    }

    /**
     * How the probe jobs ran, by lane: how many ran and how many are still queued or leased, and the time a worker
     * took per probe, from one probe's start to the next one's on the same worker (claim, transaction, recording and
     * commit included), in milliseconds.
     *
     * @param string[] $jobIds The probe jobs
     * @return array<string, array{run: int, live: int, p50: float|null, p95: float|null}>
     */
    public function probes(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT p.lane, count(*) FILTER (WHERE p.status = \'succeeded\') AS run,'
            . ' count(*) FILTER (WHERE p.status IN (\'queued\', \'leased\')) AS live,'
            . ' percentile_cont(0.5) WITHIN GROUP (ORDER BY p.gap) AS p50,'
            . ' percentile_cont(0.95) WITHIN GROUP (ORDER BY p.gap) AS p95'
            . ' FROM (SELECT lane, status, CASE WHEN status = \'succeeded\' THEN'
            . ' EXTRACT(EPOCH FROM ("finishedAt" - LAG("finishedAt") OVER ('
            . 'PARTITION BY lane, "leaseOwner", status ORDER BY "finishedAt"))) * 1000 END AS gap'
            . ' FROM jobs WHERE id = ANY(CAST(? AS text[]))) p GROUP BY p.lane',
            Enum::FETCH_ASSOC,
            [self::textArray($jobIds)]
        );

        $lanes = [];
        foreach ($rows as $row) {
            $lanes[(string) $row['lane']] = [
                'run' => (int) $row['run'],
                'live' => (int) $row['live'],
                'p50' => $row['p50'] === null ? null : round((float) $row['p50'], 1),
                'p95' => $row['p95'] === null ? null : round((float) $row['p95'], 1),
            ];
        }

        return $lanes;
    }

    /**
     * The probe jobs that are still queued or leased.
     *
     * @param string[] $jobIds
     * @return string[]
     */
    public function liveProbes(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT id FROM jobs WHERE id = ANY(CAST(? AS text[])) AND status IN (\'queued\', \'leased\') ORDER BY id',
            Enum::FETCH_ASSOC,
            [self::textArray($jobIds)]
        );

        return array_map(function ($row) {
            return (string) $row['id'];
        }, $rows);
    }

    /**
     * The live workers of each lane: running (not stopped) and seen within the heartbeat deadline (Runtime D-010).
     *
     * @param string[] $lanes
     * @param int $heartbeatDeadlineSeconds
     * @return array<string, int> Every lane given, 0 when no live worker runs it
     */
    public function liveWorkers(array $lanes, int $heartbeatDeadlineSeconds): array
    {
        $counts = array_fill_keys($lanes, 0);
        $rows = $this->db->fetchAll(
            'SELECT lanes FROM workers WHERE "stoppedAt" IS NULL'
            . ' AND "lastSeenAt" >= (now() AT TIME ZONE \'UTC\') - make_interval(secs => CAST(? AS int))',
            Enum::FETCH_ASSOC,
            [$heartbeatDeadlineSeconds]
        );
        foreach ($rows as $row) {
            foreach (array_unique(array_map('trim', explode(',', (string) $row['lanes']))) as $lane) {
                if (array_key_exists($lane, $counts)) {
                    $counts[$lane]++;
                }
            }
        }

        return $counts;
    }

    /**
     * The database's connection pool: its size (max_connections) and the client connections in use.
     *
     * @return array{max: int, inUse: int}|null Null when it cannot be read
     */
    public function connectionPool(): ?array
    {
        $connections = (new CoreLoadReader($this->db))->connections();

        return $connections === null ? null : ['max' => $connections['max'], 'inUse' => $connections['inUse']];
    }

    /**
     * A Postgres array literal of the values, each quoted and escaped, for one bound parameter.
     *
     * @param string[] $values
     * @return string
     */
    private static function textArray(array $values): string
    {
        return '{' . implode(',', array_map(function ($value) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value) . '"';
        }, $values)) . '}';
    }
}
