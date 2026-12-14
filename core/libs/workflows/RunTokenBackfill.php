<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\StartupTask;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Gives every running or waiting run that has no token its one token (Workflows D-004), and sets that token's id on
 * the run's steps. Finished runs get none, and so does a run with any token (once the engine writes tokens, they are
 * its own). The token is at the run's current node: the node of its newest queued or leased step job whose payload
 * names one (a payload that is not JSON is skipped, not fatal), else the node of its latest step, else its trigger
 * node; it is waiting when the run waits, else active. Token ids come from gen_random_uuid() so that it stays one
 * statement.
 * Run at worker start; idempotent. One statement under a transaction-level advisory lock: workers starting together
 * run it one after the other, and the runs are locked as they are read, so a run that finishes meanwhile is skipped.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunTokenBackfill implements StartupTask
{
    /**
     * The advisory lock the backfill holds while it writes.
     */
    public const LOCK = 'workflow-run-token-backfill';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The connection the tokens are written on
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'workflow run token backfill';
    }

    /**
     * Give each unfinished run without a token its token.
     *
     * @return string[] The ids of the runs given a token
     * @throws \Throwable What the statement threw, after rolling back
     */
    public function run(): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->begin();
        try {
            $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', Enum::FETCH_NUM, [self::LOCK]);
            $rows = $this->db->fetchAll(
                'WITH runs AS ('
                . ' SELECT r.id, r.status, COALESCE('
                . ' (SELECT j.node FROM (SELECT j."createdAt", j.id, CASE WHEN pg_input_is_valid(j.payload, \'jsonb\')'
                . ' THEN NULLIF(j.payload::jsonb->>\'nodeId\', \'\') END AS node FROM jobs j WHERE j."runId" = r.id'
                . ' AND j.kind = ? AND j.status IN (\'queued\', \'leased\')) j'
                . ' WHERE j.node IS NOT NULL AND length(j.node) <= 36'
                . ' ORDER BY j."createdAt" DESC, j.id DESC LIMIT 1),'
                . ' (SELECT s."nodeId" FROM workflow_run_steps s WHERE s."runId" = r.id AND s.deleted = false'
                . ' ORDER BY s.sequence DESC LIMIT 1),'
                . ' r."triggerNodeId") AS "nodeId"'
                . ' FROM workflow_runs r WHERE r.deleted = false AND r.status IN (?, ?)'
                . ' AND NOT EXISTS (SELECT 1 FROM run_tokens t WHERE t."runId" = r.id AND t.deleted = false)'
                . ' ORDER BY r.id FOR UPDATE OF r'
                . '), inserted AS ('
                . ' INSERT INTO run_tokens (id, "runId", "nodeId", status, "parentTokenId", "joinNodeId",'
                . ' "dateCreated", "dateModified", deleted)'
                . ' SELECT gen_random_uuid()::text, runs.id, runs."nodeId",'
                . ' CASE WHEN runs.status = ? THEN ? ELSE ? END, NULL, NULL, ?, ?, false FROM runs'
                . ' RETURNING id, "runId"'
                . '), stepped AS ('
                . ' UPDATE workflow_run_steps s SET "tokenId" = inserted.id FROM inserted'
                . ' WHERE s."runId" = inserted."runId" AND s."tokenId" IS NULL RETURNING s.id'
                . ') SELECT inserted."runId" FROM inserted ORDER BY inserted."runId"',
                Enum::FETCH_ASSOC,
                [
                    EventRunStarter::STEP_KIND,
                    RunStatus::RUNNING,
                    RunStatus::WAITING,
                    RunStatus::WAITING,
                    TokenStatus::WAITING,
                    TokenStatus::ACTIVE,
                    $now,
                    $now,
                ]
            );
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->isUnderTransaction()) {
                $this->db->rollback();
            }
            throw $error;
        }

        return array_map(function ($row) {
            return (string) $row['runId'];
        }, $rows);
    }
}
