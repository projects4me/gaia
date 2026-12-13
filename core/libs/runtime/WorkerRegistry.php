<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;

use function Gaia\Libraries\Utils\create_guid;

/**
 * A worker's own record in the `workers` table (Runtime D-010): it inserts its row when it starts, reports in with a
 * plain UPDATE by id (no read first) and sets `stoppedAt` on a graceful shutdown. It only reports; whether a worker is
 * overdue is the overdue view's question. Clock notifications wake a worker every tick, so the heartbeat is throttled in
 * memory to at most once per interval. Runs on the worker's control connection; times are UTC.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerRegistry
{
    private const NOW = "(now() AT TIME ZONE 'UTC')";

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var int
     */
    private $intervalSeconds;

    /**
     * @var callable fn(): float, seconds; monotonic so a clock change cannot stall the heartbeat
     */
    private $clock;

    /**
     * @var string
     */
    private $id;

    /**
     * @var float|null When the heartbeat was last written; null before the worker registered
     */
    private $lastBeatAt;

    /**
     * @var array|null [host, pid, lanes] as given to register(); kept so a registration that failed is retried
     */
    private $identity;

    /**
     * @var bool Whether the row is known to exist
     */
    private $registered = false;

    /**
     * @param AdapterInterface $db The worker's control connection
     * @param int $intervalSeconds The most often the heartbeat is written
     * @param callable|null $clock fn(): float seconds; hrtime-based by default
     */
    public function __construct(AdapterInterface $db, int $intervalSeconds, ?callable $clock = null)
    {
        $this->db = $db;
        $this->intervalSeconds = $intervalSeconds;
        $this->clock = $clock ?? function (): float {
            return hrtime(true) / 1e9;
        };
        $this->id = create_guid();
    }

    /**
     * @return string The worker's id, one per process
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Insert the worker's row: it is running and was just seen.
     *
     * @param string $host
     * @param int $pid
     * @param string[] $lanes
     * @return void
     */
    public function register(string $host, int $pid, array $lanes): void
    {
        $this->identity = [$host, $pid, $lanes];
        $this->lastBeatAt = ($this->clock)();
        $this->db->execute(
            'INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt") VALUES (?, ?, ?, ?, '
            . self::NOW . ', ' . self::NOW . ') ON CONFLICT (id) DO NOTHING',
            [$this->id, $host, $pid, implode(',', $lanes)]
        );
        $this->registered = true;
    }

    /**
     * Report in, unless the last report is within the interval.
     *
     * @return bool Whether a report was written
     */
    public function beat(): bool
    {
        $now = ($this->clock)();
        if ($this->lastBeatAt !== null && $now - $this->lastBeatAt < $this->intervalSeconds) {
            return false;
        }
        if (!$this->registered) {
            if ($this->identity === null) {
                return false;
            }
            $this->register(...$this->identity);

            return true;
        }
        $this->lastBeatAt = $now;
        $this->db->execute('UPDATE workers SET "lastSeenAt" = ' . self::NOW . ' WHERE id = ?', [$this->id]);

        return true;
    }

    /**
     * Record a graceful shutdown.
     *
     * @return void
     */
    public function stop(): void
    {
        if (!$this->registered) {
            return;
        }
        $this->db->execute(
            'UPDATE workers SET "stoppedAt" = ' . self::NOW . ', "lastSeenAt" = ' . self::NOW . ' WHERE id = ?',
            [$this->id]
        );
    }
}
