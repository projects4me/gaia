<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Replaces cost_profiles with the p50 and p95 cost of each workflow node kind and each connector operation over the
 * last WINDOW_DAYS days (Runtime D-018, PP-018). Node kinds come from finished workflow run steps (durationMs, dbWrites,
 * externalMs, payloadBytes); operations from integration deliveries (durationMs only, joined to the connection for the
 * connector key). A subject with fewer than MIN_SAMPLES samples is left out. The delete and both inserts run in one
 * transaction holding an advisory lock, so readers never see a half-written set and overlapping runs take turns.
 *
 * The window and the minimum are constants, not limits: nothing needs to tune them.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CostProfiler
{
    public const SUBJECT_NODE = 'node';

    public const SUBJECT_OPERATION = 'operation';

    /**
     * Joins a connector key and an operation into an operation profile's subject key.
     */
    private const OPERATION_KEY_SEPARATOR = ':';

    /**
     * The subject key of a connector operation's profile.
     *
     * @param  string $connectorKey
     * @param  string $operation
     * @return string
     */
    public static function operationKey(string $connectorKey, string $operation): string
    {
        return $connectorKey . self::OPERATION_KEY_SEPARATOR . $operation;
    }

    /**
     * Days of history a profile is computed from.
     */
    public const WINDOW_DAYS = 7;

    /**
     * Samples a subject needs to be written.
     */
    public const MIN_SAMPLES = 5;

    /**
     * Key of the advisory lock that serialises runs.
     */
    private const LOCK_KEY = 5856017;

    /** Measures profiled for a node; sampleCount counts the rows with a durationMs. */
    private const MEASURES = ['durationMs', 'dbWrites', 'externalMs', 'payloadBytes'];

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
     * @param  \DateTimeImmutable $now
     * @return int The profiles written
     */
    public function run(\DateTimeImmutable $now): int
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $since = $utc->modify('-' . self::WINDOW_DAYS . ' days')->format('Y-m-d H:i:s');
        $computedAt = $utc->format('Y-m-d H:i:s');

        $this->db->begin();
        try {
            $this->db->execute('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
            $this->db->execute('DELETE FROM cost_profiles');
            $written = $this->profileNodes($since, $computedAt) + $this->profileOperations($since, $computedAt);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $written;
    }

    /**
     * @param  string $since
     * @param  string $computedAt
     * @return int
     */
    private function profileNodes(string $since, string $computedAt): int
    {
        return $this->insert(
            self::SUBJECT_NODE,
            'kind',
            self::MEASURES,
            'workflow_run_steps WHERE deleted = false AND "finishedAt" IS NOT NULL'
            . ' AND "finishedAt" >= CAST(? AS timestamp)',
            $since,
            $computedAt
        );
    }

    /**
     * @param  string $since
     * @param  string $computedAt
     * @return int
     */
    private function profileOperations(string $since, string $computedAt): int
    {
        return $this->insert(
            self::SUBJECT_OPERATION,
            'connection."connectorKey" || \'' . self::OPERATION_KEY_SEPARATOR . '\' || operation',
            ['durationMs'],
            'integration_deliveries delivery JOIN integration_connections connection'
            . ' ON connection.id = delivery."connectionId"'
            . ' WHERE delivery."createdAt" >= CAST(? AS timestamp)',
            $since,
            $computedAt
        );
    }

    /**
     * @param  string   $type
     * @param  string   $keyExpression
     * @param  string[] $measures Columns to take the percentiles of; the other measures are left null.
     * @param  string   $from     The FROM and WHERE clauses, with one ? for the start of the window.
     * @param  string   $since
     * @param  string   $computedAt
     * @return int
     */
    private function insert(
        string $type,
        string $keyExpression,
        array $measures,
        string $from,
        string $since,
        string $computedAt
    ): int {
        $columns = [];
        $values = [];
        foreach (self::MEASURES as $measure) {
            foreach (['p50' => 0.5, 'p95' => 0.95] as $name => $fraction) {
                $columns[] = '"' . $name . ucfirst($measure) . '"';
                $values[] = in_array($measure, $measures, true)
                    ? 'percentile_cont(' . $fraction . ') WITHIN GROUP (ORDER BY "' . $measure . '")'
                    : 'NULL';
            }
        }
        // The key expression is a column or a concatenation, so it is also what the samples group by.
        $this->db->execute(
            'INSERT INTO cost_profiles (id, "subjectType", "subjectKey", ' . implode(', ', $columns)
            . ', "sampleCount", "windowDays", "computedAt")'
            . ' SELECT gen_random_uuid()::text, \'' . $type . '\', ' . $keyExpression . ' AS subject, '
            . implode(', ', $values) . ', COUNT(*), ' . self::WINDOW_DAYS . ', CAST(? AS timestamp)'
            . ' FROM ' . $from . ' AND "durationMs" IS NOT NULL'
            . ' GROUP BY subject HAVING COUNT(*) >= ' . self::MIN_SAMPLES,
            [$computedAt, $since]
        );

        return (int) $this->db->affectedRows();
    }
}
