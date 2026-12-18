<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Clock\ScheduleOccurrences;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * How often a trigger node starts runs (Capacity D-001), as the average runs in each UTC hour of the day (24 numbers):
 *
 * - an event trigger: the `Eventrate` history of its event in the workflow's workspace over the last 28 days, averaged
 *   over the days the history covers;
 * - a schedule trigger: its occurrences over the next 7 days (the clock's next-occurrence maths), times the projects of
 *   the workflow's scope, since each occurrence starts one run per project;
 * - an `inbound_webhook` trigger: the webhook `Eventrate` history of its connection and event type over 28 days;
 * - a `called` trigger: unknown, not counted (a note says so).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TriggerRate
{
    /**
     * Days of event history read.
     */
    public const HISTORY_DAYS = 28;

    /**
     * Days of schedule occurrences counted.
     */
    public const SCHEDULE_DAYS = 7;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var ConnectorOperations
     */
    private $operations;

    /**
     * @param AdapterInterface $db
     * @param ConnectorOperations|null $operations Finds an inbound_webhook trigger's connection
     */
    public function __construct(AdapterInterface $db, ?ConnectorOperations $operations = null)
    {
        $this->db = $db;
        $this->operations = $operations ?: new ConnectorOperations();
    }

    /**
     * The trigger's average runs per UTC hour of the day.
     *
     * @param array $node A trigger node: id, kind, config
     * @param string|null $workspaceId The workflow's workspace
     * @param \DateTimeImmutable $now
     * @param int $projects The projects of the workflow's scope; a schedule starts one run per project
     * @return array{hours: float[]|null, note: string|null} hours null when the rate is unknown
     */
    public function hourly(array $node, ?string $workspaceId, \DateTimeImmutable $now, int $projects = 1): array
    {
        $kind = (string) ($node['kind'] ?? '');
        $config = is_array($node['config'] ?? null) ? $node['config'] : [];
        $now = $now->setTimezone(new \DateTimeZone('UTC'));

        if ($kind === NodeKindCatalog::CALLED) {
            return self::unknown('The called trigger runs only when another workflow calls it: its rate is unknown'
                . ' and not counted.');
        }
        if ($kind === TriggerEventCatalog::SCHEDULE) {
            return $this->schedule($config, $now, $projects);
        }
        if ($kind === NodeKindCatalog::INBOUND_WEBHOOK) {
            return $this->webhook($config, $workspaceId, $now);
        }

        return [
            'hours' => $this->history(
                '"workspaceId" IS NOT DISTINCT FROM CAST(? AS varchar) AND source = ? AND name = ?',
                [$workspaceId, EventRateRollup::SOURCE_EVENT, $kind],
                $now
            ),
            'note' => null,
        ];
    }

    /**
     * @param array $config The schedule trigger's cron and timezone
     * @param \DateTimeImmutable $now UTC
     * @param int $projects The projects of the workflow's scope
     * @return array
     */
    private function schedule(array $config, \DateTimeImmutable $now, int $projects): array
    {
        try {
            $occurrences = ScheduleOccurrences::cron((string) ($config['cron'] ?? ''), (string) ($config['timezone'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            return self::unknown('A schedule trigger cannot be read (' . $e->getMessage() . '): it is not counted.');
        }
        if ($projects < 1) {
            return self::unknown('A schedule trigger starts one run per project of the scope, and the scope has no'
                . ' project: it is not counted.');
        }
        $hours = array_fill(0, 24, 0.0);
        $until = $now->modify('+' . self::SCHEDULE_DAYS . ' days');
        $at = $occurrences->nextAfter($now);
        while ($at !== null && $at <= $until) {
            $hours[(int) $at->setTimezone(new \DateTimeZone('UTC'))->format('G')] += $projects / self::SCHEDULE_DAYS;
            $at = $occurrences->nextAfter($at);
        }

        return ['hours' => $hours, 'note' => null];
    }

    /**
     * @param array $config The inbound_webhook trigger's connection (name) and eventType
     * @param string|null $workspaceId
     * @param \DateTimeImmutable $now UTC
     * @return array
     */
    private function webhook(array $config, ?string $workspaceId, \DateTimeImmutable $now): array
    {
        $connection = $this->operations->connection($workspaceId, (string) ($config['connection'] ?? ''));
        if ($connection === null) {
            return self::unknown('An inbound_webhook trigger names no connection of the workspace: its rate is'
                . ' unknown and not counted.');
        }

        return [
            'hours' => $this->history(
                'source = ? AND "connectionId" = ? AND name = ?',
                [EventRateRollup::SOURCE_WEBHOOK, $connection['id'], (string) ($config['eventType'] ?? '')],
                $now
            ),
            'note' => null,
        ];
    }

    /**
     * The average count per UTC hour of the day of the event rates matching the condition over the history window,
     * divided by the days the history covers (from its first hour; at least 1), so a short history is not diluted.
     *
     * @param string $condition On event_rates, with placeholders
     * @param array $bind
     * @param \DateTimeImmutable $now UTC
     * @return float[]
     */
    private function history(string $condition, array $bind, \DateTimeImmutable $now): array
    {
        $window = array_merge($bind, [
            $now->modify('-' . self::HISTORY_DAYS . ' days')->format('Y-m-d H:00:00'),
            $now->format('Y-m-d H:00:00'),
        ]);
        $where = ' WHERE ' . $condition
            . ' AND "hourStart" >= CAST(? AS timestamp) AND "hourStart" < CAST(? AS timestamp)';
        $rows = $this->db->fetchAll(
            'SELECT CAST(EXTRACT(HOUR FROM "hourStart") AS int) AS hour, SUM(count) AS total FROM event_rates'
            . $where . ' GROUP BY 1',
            Enum::FETCH_ASSOC,
            $window
        );
        $hours = array_fill(0, 24, 0.0);
        if ($rows === []) {
            return $hours;
        }
        $first = $this->db->fetchColumn('SELECT MIN("hourStart") FROM event_rates' . $where, $window);
        $covered = ($now->getTimestamp() - (new \DateTimeImmutable((string) $first, new \DateTimeZone('UTC')))->getTimestamp()) / 86400;
        $days = max(1, min(self::HISTORY_DAYS, (int) ceil($covered)));
        foreach ($rows as $row) {
            $hours[(int) $row['hour']] = (float) $row['total'] / $days;
        }

        return $hours;
    }

    /**
     * @param string $note
     * @return array
     */
    private static function unknown(string $note): array
    {
        return ['hours' => null, 'note' => $note];
    }
}
