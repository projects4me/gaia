<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The clock state table (`clock_state`, Schedules D-002): one row per
 * subscriber holding its latest tick. Recording a tick is one statement and
 * one round trip: an upsert on the unique subscriber that only writes for a
 * later slot (`at`), and a pg_notify on p4m_clock for the rows it wrote. The
 * statement is atomic, so a worker woken by the notification sees the tick.
 * No row is added per tick, and nothing is read before the write.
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
     * Insert the subscriber's row, or update it in place when the tick is for
     * a later slot. `at` is Hermes' wall-clock-aligned time, so it names the
     * slot: several Hermes replicas sending the same slot (with their own
     * sequences) change the row once and notify once, and a late tick for an
     * older slot changes nothing. `lastTickAt` is the database clock in UTC. The
     * second branch of the UNION returns the stored row's id, in the same
     * statement, when the tick wrote nothing.
     */
    private const UPSERT = 'WITH up AS (INSERT INTO clock_state (id, subscriber, "sequence", "at", "intervalSeconds", "lastTickAt", deleted)'
        . ' VALUES (?, ?, ?, ?, ?, (now() AT TIME ZONE \'UTC\'), false)'
        . ' ON CONFLICT (subscriber) DO UPDATE SET "sequence" = EXCLUDED."sequence", "at" = EXCLUDED."at",'
        . ' "intervalSeconds" = EXCLUDED."intervalSeconds", "lastTickAt" = EXCLUDED."lastTickAt", deleted = false'
        . ' WHERE clock_state."at" < EXCLUDED."at"'
        . ' RETURNING id)'
        . ' SELECT id, pg_notify(?, ?)::text AS notified FROM up'
        . ' UNION ALL SELECT id, NULL::text FROM clock_state WHERE subscriber = ? AND NOT EXISTS (SELECT 1 FROM up)';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db the shared `db` service
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Record the subscriber's tick and notify the workers, in one statement.
     * A tick for a slot already recorded, or an older one, changes nothing and
     * notifies no one; the call still succeeds.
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
        $row = $this->db->fetchOne(
            self::UPSERT,
            Enum::FETCH_ASSOC,
            [$newId, $subscriber, $sequence, $at, $intervalSeconds, self::CHANNEL, $subscriber, $subscriber]
        );

        if (!is_array($row) || !isset($row['id'])) {
            // Two replicas inserting a subscriber's first tick at once: the loser's snapshot
            // does not hold the winner's new row, so read it back in a new statement.
            $row = $this->db->fetchOne(
                'SELECT id FROM clock_state WHERE subscriber = ?',
                Enum::FETCH_ASSOC,
                [$subscriber]
            );
        }

        if (!is_array($row) || !isset($row['id'])) {
            throw new \RuntimeException("The clock tick of {$subscriber} was not recorded.");
        }

        return (string) $row['id'];
    }
}
