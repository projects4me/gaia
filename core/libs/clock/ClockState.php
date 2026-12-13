<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Utils\TransactionScope;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The clock state table (`clock_state`, Schedules D-002): one row per
 * subscriber holding its latest tick. Recording a tick is a single upsert on
 * the unique subscriber followed, in the same transaction, by NOTIFY
 * p4m_clock, so a worker woken by the notification always sees the tick. No
 * row is added per tick.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ClockState
{
    /**
     * The Postgres channel the workers LISTEN on for clock ticks.
     */
    public const CHANNEL = 'p4m_clock';

    /**
     * Insert the subscriber's row, or update it in place. `lastTickAt` is the
     * database clock in UTC. The CTE reads the stored sequence from the
     * statement's snapshot, so the previous sequence comes back with no
     * second query. A tick older than the stored one (a retry or a slow
     * request finishing after a newer tick) leaves the row as it is and
     * returns no row: a restart sends a later `at`, so it is still recorded.
     */
    private const UPSERT = 'WITH previous AS (SELECT "sequence" FROM clock_state WHERE subscriber = ?)'
        . ' INSERT INTO clock_state (id, subscriber, "sequence", "at", "intervalSeconds", "lastTickAt", deleted)'
        . ' VALUES (?, ?, ?, ?, ?, (now() AT TIME ZONE \'UTC\'), false)'
        . ' ON CONFLICT (subscriber) DO UPDATE SET "sequence" = EXCLUDED."sequence", "at" = EXCLUDED."at",'
        . ' "intervalSeconds" = EXCLUDED."intervalSeconds", "lastTickAt" = EXCLUDED."lastTickAt", deleted = false'
        . ' WHERE EXCLUDED."at" > clock_state."at"'
        . ' OR (EXCLUDED."at" = clock_state."at" AND EXCLUDED."sequence" >= clock_state."sequence")'
        . ' RETURNING id, (SELECT "sequence" FROM previous) AS "previousSequence"';

    /**
     * The id of the subscriber's row, read when a stale tick was skipped.
     */
    private const ROW_ID = 'SELECT id FROM clock_state WHERE subscriber = ?';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var object|null logger with a warning() method
     */
    private $logger;

    /**
     * @param AdapterInterface $db     the shared `db` service
     * @param object|null      $logger logger with a warning() method
     */
    public function __construct(AdapterInterface $db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Record the subscriber's latest tick and notify the workers. A sequence
     * lower than the stored one means Hermes restarted: the tick is recorded
     * all the same and the reset logged. Since the sequence then climbs again
     * from the new start, each restart is logged once. A tick older than the
     * stored one changes nothing and notifies no one.
     *
     * @param  string $newId           the id the row gets when it is the subscriber's first tick
     * @param  string $subscriber
     * @param  int    $sequence
     * @param  string $at              Hermes' time, UTC 'Y-m-d H:i:s'
     * @param  int    $intervalSeconds
     * @return string the id of the subscriber's row
     */
    public function record(string $newId, string $subscriber, int $sequence, string $at, int $intervalSeconds): string
    {
        $scope = new TransactionScope($this->db);
        $row = $scope->run(
            function () use ($newId, $subscriber, $sequence, $at, $intervalSeconds) {
                $row = $this->db->fetchOne(
                    self::UPSERT,
                    Enum::FETCH_ASSOC,
                    [$subscriber, $newId, $subscriber, $sequence, $at, $intervalSeconds]
                );
                if (!is_array($row) || !isset($row['id'])) {
                    $stored = $this->db->fetchOne(self::ROW_ID, Enum::FETCH_ASSOC, [$subscriber]);

                    return is_array($stored) && isset($stored['id']) ? ['id' => $stored['id'], 'stale' => true] : $row;
                }
                $this->db->fetchOne('SELECT pg_notify(?, ?)', Enum::FETCH_ASSOC, [self::CHANNEL, $subscriber]);

                return $row;
            },
            function ($row) {
                return is_array($row) && isset($row['id']);
            }
        );
        if (!is_array($row) || !isset($row['id'])) {
            throw new \RuntimeException("The clock tick of {$subscriber} was not recorded.");
        }

        if (empty($row['stale']) && self::isReset($row['previousSequence'] ?? null, $sequence) && $this->logger !== null) {
            $this->logger->warning(
                "Clock tick sequence of {$subscriber} went back from {$row['previousSequence']} to {$sequence}: Hermes restarted."
            );
        }

        return (string) $row['id'];
    }

    /**
     * Whether the new sequence is lower than the stored one (Hermes restarted).
     *
     * @param  mixed $previous the stored sequence, null for a first tick
     * @param  int   $sequence
     * @return bool
     */
    public static function isReset($previous, int $sequence): bool
    {
        return $previous !== null && $sequence < (int) $previous;
    }
}
