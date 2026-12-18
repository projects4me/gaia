<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Rolls the outbox and the webhook inbox up into event_rates, one row per workspace, name and hour (Runtime D-017,
 * PP-018). For each source it counts every complete hour that has no rows yet, so a rerun finds nothing new and leaves
 * the counts as they are; the first run takes whatever the outbox and inbox still hold. One INSERT ... SELECT per
 * source, both inside one transaction that holds an advisory lock, so two overlapping runs take turns and the second
 * finds the hours done. ON CONFLICT DO UPDATE only backs this up for rows with a workspace and a connection, because
 * Postgres treats NULLs as distinct in the unique index.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventRateRollup
{
    public const SOURCE_EVENT = 'event';

    public const SOURCE_WEBHOOK = 'webhook';

    /**
     * Key of the advisory lock that serialises runs.
     */
    private const LOCK_KEY = 5855016;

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
     * Rolls up every complete hour before the one `$now` is in that has no rows for its source yet.
     *
     * @param  \DateTimeImmutable $now
     * @return int The rows written
     */
    public function run(\DateTimeImmutable $now): int
    {
        $before = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:00:00');

        $this->db->begin();
        try {
            $this->db->execute('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
            $written = $this->rollUpAll($before);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $written;
    }

    /**
     * @param  string $before The start of the current hour.
     * @return int
     */
    private function rollUpAll(string $before): int
    {
        return $this->rollUp(
            self::SOURCE_EVENT,
            'SELECT "workspaceId", "eventName" AS name, NULL AS "connectionId", {hour} AS "hourStart", COUNT(*) AS count'
            . ' FROM outbox WHERE {time} < CAST(? AS timestamp)'
            . ' GROUP BY "workspaceId", "eventName", {hour}',
            '"createdAt"',
            $before
        ) + $this->rollUp(
            self::SOURCE_WEBHOOK,
            'SELECT "workspaceId", "eventType" AS name, "connectionId", {hour} AS "hourStart", COUNT(*) AS count'
            . ' FROM integration_inbox WHERE {time} < CAST(? AS timestamp)'
            . ' GROUP BY "workspaceId", "eventType", "connectionId", {hour}',
            '"receivedAt"',
            $before
        );
    }

    /**
     * @param  string $source
     * @param  string $select The counting query, with {time} and {hour} for the source's time column.
     * @param  string $timeColumn
     * @param  string $before The start of the current hour.
     * @return int
     */
    private function rollUp(string $source, string $select, string $timeColumn, string $before): int
    {
        $select = str_replace(
            ['{time}', '{hour}'],
            [$timeColumn, "date_trunc('hour', " . $timeColumn . ')'],
            $select
        );
        $this->db->execute(
            'INSERT INTO event_rates (id, "workspaceId", source, name, "connectionId", "hourStart", count)'
            . " SELECT gen_random_uuid()::text, rolled.\"workspaceId\", ?, rolled.name,"
            . ' rolled."connectionId", rolled."hourStart", rolled.count FROM (' . $select . ') rolled'
            . ' WHERE NOT EXISTS (SELECT 1 FROM event_rates done WHERE done.source = ?'
            . ' AND done."hourStart" = rolled."hourStart")'
            . ' ON CONFLICT ("workspaceId", source, name, "connectionId", "hourStart") DO UPDATE SET count = EXCLUDED.count',
            [$source, $before, $source]
        );

        return (int) $this->db->affectedRows();
    }
}
