<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Runtime\JobDeferred;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Di\Di;

/**
 * Decides when a connection's jobs wait, and holds its runtime key connection:<id> to match (Integrations D-009):
 *
 * - a connection an admin paused or disabled holds its key until it is saved active again (its jobs can still be
 *   cancelled);
 * - an open circuit holds the key until circuitRetryAt, when the circuit is half-open and one probe may run;
 * - anything else, a deleted connection included, releases it (a deleted connection's jobs are then refused).
 *
 * The holds are written on the given connection, so a save's or a circuit change's hold joins its transaction.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionKeyHolds
{
    public const REASON_CIRCUIT_OPEN = 'circuit_open';

    /**
     * How long a job that finds its connection paused holds the key: the save that paused it holds it for good, but a
     * job that read the row just before the save set it active again must not hold it for good after that save.
     */
    public const PAUSE_RECHECK_SECONDS = 60;

    /**
     * The statuses an admin sets that hold the connection's jobs. needs_attention still refuses them (D-006).
     */
    private const HOLDING_STATUSES = [ConnectionStatus::PAUSED, ConnectionStatus::DISABLED];

    private AdapterInterface $db;
    private JobQueue $queue;

    /**
     * @param AdapterInterface $db    Reads the connections
     * @param JobQueue         $queue Writes the holds, on the same connection
     */
    public function __construct(AdapterInterface $db, JobQueue $queue)
    {
        $this->db = $db;
        $this->queue = $queue;
    }

    /**
     * The holds on the shared `db` connection, so a save's hold joins the save's transaction.
     *
     * @return self
     */
    public static function onSharedConnection(): self
    {
        $db = Di::getDefault()->getShared('db');

        return new self($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
    }

    /**
     * Whether a job of this connection must wait instead of running, and until when.
     *
     * @param array $row The connection row (ConnectionHealth::find): status, circuitState, circuitRetryAt
     * @return JobDeferred|null What to throw; null when the job may run (a half-open circuit's probe included)
     */
    public function deferral(array $row): ?JobDeferred
    {
        $key = IntegrationExecuteJob::concurrencyKey((string) $row['id']);
        if (in_array($row['status'], self::HOLDING_STATUSES, true)) {
            return new JobDeferred(
                $key,
                new \DateTimeImmutable('+' . self::PAUSE_RECHECK_SECONDS . ' seconds', new \DateTimeZone('UTC')),
                self::statusReason((string) $row['status'])
            );
        }
        $retryAt = self::circuitRetryAt($row);
        if ($retryAt !== null && $retryAt->getTimestamp() > time()) {
            return new JobDeferred($key, $retryAt, self::REASON_CIRCUIT_OPEN);
        }

        return null;
    }

    /**
     * Hold or release the keys of these connections from their stored state.
     *
     * @param string[] $ids
     * @return int How many keys were written
     */
    public function sync(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), 'strlen')));
        if ($ids === []) {
            return 0;
        }
        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT id, status, deleted, "circuitState", "circuitRetryAt" FROM integration_connections'
            . ' WHERE id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))',
            Enum::FETCH_ASSOC,
            [json_encode($ids)]
        ) as $row) {
            $rows[(string) $row['id']] = $row;
        }
        foreach ($ids as $id) {
            $this->apply($id, $rows[$id] ?? null);
        }

        return count($ids);
    }

    /**
     * Every live connection's key, as when a worker starts.
     *
     * @return int How many keys were written
     */
    public function syncAll(): int
    {
        $ids = $this->db->fetchAll(
            'SELECT id FROM integration_connections WHERE deleted = false',
            Enum::FETCH_COLUMN
        );

        return $this->sync(array_map('strval', $ids));
    }

    /**
     * @param string     $id
     * @param array|null $row Null when there is no such connection
     * @return void
     */
    private function apply(string $id, ?array $row): void
    {
        $key = IntegrationExecuteJob::concurrencyKey($id);
        if ($row === null || in_array($row['deleted'], [true, 't', '1', 1], true)) {
            $this->queue->releaseKey($key);
            return;
        }
        if (in_array($row['status'], self::HOLDING_STATUSES, true)) {
            // The latest hold the queue keeps: until a save sets the connection active again.
            $this->queue->holdKey($key, new \DateTimeImmutable('9999-12-31 23:59:59', new \DateTimeZone('UTC')), self::statusReason((string) $row['status']));
            return;
        }
        $retryAt = self::circuitRetryAt($row);
        if ($retryAt !== null) {
            // A time already past releases the key (JobQueue::holdKey).
            $this->queue->holdKey($key, $retryAt, self::REASON_CIRCUIT_OPEN);
            return;
        }
        $this->queue->releaseKey($key);
    }

    /**
     * When an open circuit lets its probe run; null when the circuit is closed.
     *
     * @param array $row
     * @return \DateTimeImmutable|null
     */
    private static function circuitRetryAt(array $row): ?\DateTimeImmutable
    {
        if (($row['circuitState'] ?? CircuitBreaker::CLOSED) !== CircuitBreaker::OPEN || empty($row['circuitRetryAt'])) {
            return null;
        }

        return new \DateTimeImmutable((string) $row['circuitRetryAt'], new \DateTimeZone('UTC'));
    }

    /**
     * @param string $status
     * @return string
     */
    private static function statusReason(string $status): string
    {
        return 'connection_' . $status;
    }
}
