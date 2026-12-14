<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Cancels a workflow run (Runtime D-008): a running or waiting run becomes cancelled, its waiting steps are cancelled
 * so no actor's answer carries it on, every live token of it is cancelled (RunTokens), and its jobs are cancelled
 * (queued) or flagged (leased), all in one transaction. The live runs its sub-processes called are cancelled with
 * it, down the tree; a called run cancelled on its own resumes its caller's sub-process step by `failed`
 * (SubProcessReturn, Workflows D-011).
 *
 * The run's row is updated first, which waits for a step job holding the run's lock (WorkflowStepJob) and then sees
 * where that step left the run: a run the step finished is not cancelled, and the job the step queued is.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunCancellation
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var JobQueue
     */
    private $queue;

    /**
     * @var SubProcessReturn
     */
    private $returns;

    /**
     * @param AdapterInterface $db    The connection the cancel's transaction runs on, the queue's too
     * @param JobQueue         $queue
     * @param SubProcessReturn|null $returns Fails the caller of a called run that is cancelled.
     */
    public function __construct(AdapterInterface $db, JobQueue $queue, ?SubProcessReturn $returns = null)
    {
        $this->db = $db;
        $this->queue = $queue;
        $this->returns = $returns ?: new SubProcessReturn(
            new QueuedStepResumer($queue),
            null,
            new LoopProgress($db, new RunLauncher($db, $queue))
        );
    }

    /**
     * Cancel the run.
     *
     * @param  string $runId
     * @return bool False when the run is not running, waiting or compensating (it ended, or is gone); nothing changes
     *              then. Cancelling never compensates: a compensating run stops its compensation.
     */
    public function cancel(string $runId): bool
    {
        $this->db->begin();
        try {
            if (!$this->cancelOne($runId, RunJournal::now())) {
                $this->db->rollback();

                return false;
            }
            $run = $this->db->fetchOne(
                'SELECT id, inputs FROM workflow_runs WHERE id = ?',
                Enum::FETCH_ASSOC,
                [$runId]
            );
            // A called run cancelled on its own fails its caller's sub-process step.
            $this->returns->cancelled($run ?: ['id' => $runId], new RunJournal($this->returns));
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return true;
    }

    /**
     * Cancels a live run and, first, the live runs its sub-processes called (Workflows D-011), down the tree.
     *
     * @param  string $runId
     * @param  string $now
     * @return bool False when the run is not live.
     */
    private function cancelOne(string $runId, string $now): bool
    {
        $this->db->execute(
            'UPDATE workflow_runs SET status = ?, "finishedAt" = ?, "dateModified" = ?'
            . ' WHERE id = ? AND deleted = false AND status IN (?, ?, ?)',
            [RunStatus::CANCELLED, $now, $now, $runId, RunStatus::RUNNING, RunStatus::WAITING, RunStatus::COMPENSATING]
        );
        if ($this->db->affectedRows() !== 1) {
            return false;
        }
        $this->db->execute(
            'UPDATE workflow_run_steps SET status = ?, "finishedAt" = ?, "dateModified" = ?'
            . ' WHERE "runId" = ? AND status = ?',
            [RunStatus::CANCELLED, $now, $now, $runId, RunStatus::WAITING]
        );
        (new RunTokens($this->db))->endAll($runId, TokenStatus::CANCELLED);
        $this->queue->cancelRunJobs($runId);
        $called = $this->db->fetchAll(
            'SELECT id FROM workflow_runs WHERE "parentRunId" = ? AND "eventName" = ? AND deleted = false'
            . ' AND status IN (?, ?, ?)',
            Enum::FETCH_ASSOC,
            [$runId, NodeKindCatalog::CALLED, RunStatus::RUNNING, RunStatus::WAITING, RunStatus::COMPENSATING]
        );
        foreach ($called as $child) {
            $this->cancelOne((string) $child['id'], $now);
        }

        return true;
    }
}
