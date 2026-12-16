<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Reads the core's load from the database for backpressure (Reliability §4.3): the client connections in use against
 * max_connections (pg_stat_activity), and the jobs waiting in the queue. A failed read logs a "backpressure signal
 * unavailable" line and returns null, so backpressure fails open.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CoreLoadReader
{
    /**
     * @var AdapterInterface
     */
    private $db;

    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * The client connections in use and the server's max_connections, or null when they cannot be read.
     *
     * @return array{inUse: int, max: int}|null
     */
    public function connections(): ?array
    {
        try {
            $row = $this->db->fetchOne(
                'SELECT (SELECT count(*) FROM pg_stat_activity WHERE backend_type = \'client backend\') AS "inUse",'
                . ' current_setting(\'max_connections\')::int AS "max"',
                Enum::FETCH_ASSOC
            );
        } catch (\Throwable $e) {
            $this->log('database connections: ' . $e->getMessage());

            return null;
        }

        if (!is_array($row) || !is_numeric($row['inUse'] ?? null) || !is_numeric($row['max'] ?? null)) {
            return null;
        }

        return ['inUse' => (int) $row['inUse'], 'max' => (int) $row['max']];
    }

    /**
     * The jobs waiting in the queue (status queued, due or not), or null when they cannot be counted.
     *
     * @return int|null
     */
    public function queuedJobs(): ?int
    {
        try {
            $row = $this->db->fetchOne(
                'SELECT count(*) AS queued FROM jobs WHERE status = ?',
                Enum::FETCH_ASSOC,
                ['queued']
            );
        } catch (\Throwable $e) {
            $this->log('queued jobs: ' . $e->getMessage());

            return null;
        }

        return is_array($row) && is_numeric($row['queued'] ?? null) ? (int) $row['queued'] : null;
    }

    /**
     * @param string $detail
     * @return void
     */
    private function log(string $detail): void
    {
        global $logger;
        if ($logger) {
            $logger->warning('backpressure signal unavailable: ' . $detail);
        }
    }
}
