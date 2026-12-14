<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\StartupTask;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use function Gaia\Libraries\Utils\create_guid;

/**
 * Gives every Active workflow that was activated before versions were stored its version (Workflows D-001): a
 * Workflowversion of its current graph, numbered with its current `version`, and pins its running and waiting runs
 * to it. Run at worker start; idempotent. Each workflow is done in a transaction of its own under its publish lock
 * (WorkflowPublisher::LOCK_PREFIX), so workers starting together, or a publish racing the backfill, write each
 * version once, and one workflow that fails does not stop the others.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowVersionBackfill implements StartupTask
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var WorkflowSnapshot
     */
    private $snapshots;

    /**
     * @var WorkflowGraphReader
     */
    private $reader;

    /**
     * @param AdapterInterface         $db The connection the versions and pins are written on
     * @param WorkflowSnapshot|null    $snapshots
     * @param WorkflowGraphReader|null $reader
     */
    public function __construct(
        AdapterInterface $db,
        ?WorkflowSnapshot $snapshots = null,
        ?WorkflowGraphReader $reader = null
    ) {
        $this->db = $db;
        $this->snapshots = $snapshots ?: new WorkflowSnapshot();
        $this->reader = $reader ?: new WorkflowGraphReader();
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'workflow version backfill';
    }

    /**
     * Backfill every Active workflow without a version.
     *
     * @return string[] The ids of the workflows given a version
     * @throws \Throwable What the first failing workflow threw, after the others were tried
     */
    public function run(): array
    {
        $done = [];
        $failure = null;
        foreach ($this->unversioned() as $workflowId) {
            try {
                if ($this->backfill($workflowId)) {
                    $done[] = $workflowId;
                }
            } catch (\Throwable $error) {
                $failure = $failure ?: $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $done;
    }

    /**
     * The ids of the live Active workflows that have no live version.
     *
     * @return string[]
     */
    private function unversioned(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT w."id" FROM "workflows" w WHERE w."deleted" = false AND w."status" = ? AND NOT EXISTS ('
            . 'SELECT 1 FROM "workflow_versions" v WHERE v."workflowId" = w."id" AND v."deleted" = false) ORDER BY w."id"',
            Enum::FETCH_ASSOC,
            [WorkflowStatus::ACTIVE]
        );

        return array_map(function ($row) {
            return (string) $row['id'];
        }, $rows);
    }

    /**
     * Write one workflow's version and pin its runs, in a transaction of its own.
     *
     * @param  string $workflowId
     * @return bool Whether this call wrote the version (false when another worker did, or it is no longer Active)
     */
    private function backfill(string $workflowId): bool
    {
        $this->db->begin();
        try {
            $this->db->fetchOne(
                'SELECT pg_advisory_xact_lock(hashtext(?))',
                Enum::FETCH_NUM,
                [WorkflowPublisher::LOCK_PREFIX . $workflowId]
            );
            $workflow = $this->db->fetchOne(
                'SELECT w."version", w."modifiedUser", w."dateModified" FROM "workflows" w WHERE w."id" = ? AND w."deleted" = false'
                . ' AND w."status" = ? AND NOT EXISTS (SELECT 1 FROM "workflow_versions" v WHERE v."workflowId" = w."id"'
                . ' AND v."deleted" = false)',
                Enum::FETCH_ASSOC,
                [$workflowId, WorkflowStatus::ACTIVE]
            );
            if (!$workflow) {
                $this->db->commit();
                return false;
            }
            $versionId = create_guid();
            $number = max(1, (int) $workflow['version']);
            $snapshot = $this->snapshots->build($this->reader->nodes($workflowId), $this->reader->edges($workflowId));
            $this->db->execute(
                'INSERT INTO "workflow_versions" ("id", "workflowId", "number", "graph", "graphHash", "publishedBy",'
                . ' "publishedAt", "deleted") VALUES (?, ?, ?, ?, ?, ?, ?, false)',
                [
                    $versionId,
                    $workflowId,
                    $number,
                    $this->snapshots->encode($snapshot),
                    $this->snapshots->hash($snapshot),
                    $workflow['modifiedUser'] !== null && $workflow['modifiedUser'] !== '' ? (string) $workflow['modifiedUser'] : null,
                    $workflow['dateModified'] ?: gmdate('Y-m-d H:i:s'),
                ]
            );
            if ((int) $workflow['version'] !== $number) {
                $this->db->execute('UPDATE "workflows" SET "version" = ? WHERE "id" = ?', [$number, $workflowId]);
            }
            $this->db->execute(
                'UPDATE "workflow_runs" SET "workflowVersionId" = ?, "workflowVersion" = ? WHERE "workflowId" = ?'
                . ' AND "deleted" = false AND "status" IN (?, ?) AND ("workflowVersionId" IS NULL OR "workflowVersionId" = \'\')',
                [$versionId, $number, $workflowId, RunStatus::RUNNING, RunStatus::WAITING]
            );
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->isUnderTransaction()) {
                $this->db->rollback();
            }
            throw $error;
        }

        return true;
    }
}
