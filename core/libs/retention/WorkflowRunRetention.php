<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Deletes the workflow runs that finished (completed, failed or cancelled) before the cutoff, with their steps, tokens
 * and actor steps, in one statement (so one transaction per batch). A run that is running, waiting or compensating is
 * never touched, and neither is a finished child run whose parent run is still unfinished: the parent's journal
 * still points at it. The status is checked again on the row being deleted. Jobs and integration deliveries keep a run
 * id as plain text (no foreign key, the overdue view joins runs loosely), so they stay. The `finished_finishedAt`
 * index on workflow_runs serves the query.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowRunRetention implements RetentionTarget
{
    private const FINISHED = "('completed', 'failed', 'cancelled')";

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var int
     */
    private $periodDays;

    /**
     * @param AdapterInterface $db
     * @param int              $periodDays
     */
    public function __construct(AdapterInterface $db, int $periodDays)
    {
        $this->db = $db;
        $this->periodDays = $periodDays;
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'workflowRuns';
    }

    /**
     * {@inheritdoc}
     */
    public function periodDays(): int
    {
        return $this->periodDays;
    }

    /**
     * {@inheritdoc}
     */
    public function deleteBatch(\DateTimeImmutable $cutoff, int $limit): int
    {
        $cutoff = $cutoff->format('Y-m-d H:i:s');
        $finished = self::FINISHED;
        $row = $this->db->fetchOne(
            'WITH gone AS ('
            . ' DELETE FROM workflow_runs WHERE id IN ('
            . ' SELECT c.id FROM workflow_runs c WHERE c.status IN ' . $finished
            . ' AND c."finishedAt" < CAST(? AS timestamp)'
            . ' AND NOT EXISTS (SELECT 1 FROM workflow_runs p WHERE p.id = c."parentRunId"'
            . ' AND p.status NOT IN ' . $finished . ')'
            . ' LIMIT CAST(? AS int)'
            . ' ) AND status IN ' . $finished . ' RETURNING id'
            . '), steps AS ('
            . ' DELETE FROM workflow_run_steps WHERE "runId" IN (SELECT id FROM gone)'
            . '), tokens AS ('
            . ' DELETE FROM run_tokens WHERE "runId" IN (SELECT id FROM gone)'
            . '), actors AS ('
            . ' DELETE FROM workflow_actor_steps WHERE "runId" IN (SELECT id FROM gone)'
            . ') SELECT COUNT(*) AS removed FROM gone',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$cutoff, $limit]
        );

        return (int) ($row['removed'] ?? 0);
    }
}
