<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Retries a failed workflow run from the step that failed (BPM failed -> running): the failed token is reopened at the
 * failed step's node, the run is running again, and a new step job is queued for the node at the run's next sequence,
 * which journals the step again beside the failed row. The run stays on its pinned version and in its chain, and its
 * step budget (counted over the journal) still applies. The tokens the failure cancelled stay cancelled.
 *
 * The run's row is locked first, so a retry meets a step job or a cancel in order. The chain's budget (ChainBudget) is
 * checked again: a chain that used its budget is refused. A run that compensated (Workflows D-009) is refused: its
 * completed steps were undone.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunRetry
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var WorkflowStepQueue
     */
    private $steps;

    /**
     * @var WorkflowWalk
     */
    private $walk;

    /**
     * @param AdapterInterface         $db    The connection the retry's transaction runs on, the queue's too
     * @param JobQueue                 $jobs
     * @param WorkflowGraphSource|null $versions
     */
    public function __construct(AdapterInterface $db, JobQueue $jobs, ?WorkflowGraphSource $versions = null)
    {
        $this->db = $db;
        $this->steps = new WorkflowStepQueue($jobs);
        $this->walk = new WorkflowWalk($versions ?: new WorkflowVersionGraph());
    }

    /**
     * Retry the run.
     *
     * @param  string $runId
     * @return void
     * @throws RunRetryRefusal When the run is not failed, has no failed step, compensated, or its chain is out of budget.
     */
    public function retry(string $runId): void
    {
        $this->db->begin();
        try {
            $this->reopen($runId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * @param  string $runId
     * @return void
     */
    private function reopen(string $runId): void
    {
        $run = $this->db->fetchOne(
            'SELECT id, status, chain, "workflowVersionId" FROM workflow_runs WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$runId]
        );
        if (!$run || $run['status'] !== RunStatus::FAILED) {
            throw new RunRetryRefusal('Only a failed run can be retried.', 422);
        }
        $failed = $this->db->fetchOne(
            'SELECT "tokenId", "nodeId", kind FROM workflow_run_steps WHERE "runId" = ? AND status = ? AND deleted = false'
            . ' AND (port IS NULL OR port = \'\') ORDER BY sequence DESC LIMIT 1',
            Enum::FETCH_ASSOC,
            [$runId, RunStatus::FAILED]
        );
        $versionId = (string) ($run['workflowVersionId'] ?? '');
        $node = $failed && $versionId !== '' ? $this->walk->node($versionId, (string) $failed['nodeId']) : null;
        if ($node === null) {
            throw new RunRetryRefusal('The run has no failed step to retry.', 422);
        }
        if ($this->compensated($runId, $versionId)) {
            throw new RunRetryRefusal('A run whose steps were compensated cannot be retried.', 422);
        }
        if ((new ChainBudget($this->db))->exhausted($run['chain'] ?? null)) {
            throw new RunRetryRefusal('The run\'s chain used its budget of runs.', 422);
        }

        $tokens = new RunTokens($this->db);
        $tokenId = (string) ($failed['tokenId'] ?? '');
        if ($tokenId === '') {
            $tokenId = $tokens->open($runId, $node['id']);
        } else {
            $tokens->move($tokenId, $node['id'], TokenStatus::ACTIVE);
        }
        $this->db->execute(
            'UPDATE workflow_runs SET status = ?, error = NULL, "finishedAt" = NULL, "dateModified" = ? WHERE id = ?',
            [RunStatus::RUNNING, RunJournal::now(), $runId]
        );
        $sequence = (new RunSequence($this->db))->next($runId);
        $this->steps->queue($node['kind'], $runId, $node['id'], $sequence, $sequence, null, $tokenId, $node['config'] ?? []);
    }

    /**
     * Whether a compensation ran in the run (Workflows D-009): one of its steps is at a node a `compensate` edge
     * leads to. Its completed steps were undone, so the run cannot go on from its failed step.
     *
     * @param  string $runId
     * @param  string $versionId
     * @return bool
     */
    private function compensated(string $runId, string $versionId): bool
    {
        $nodeIds = $this->db->fetchAll(
            'SELECT DISTINCT "nodeId" FROM workflow_run_steps WHERE "runId" = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$runId]
        );
        foreach (array_column($nodeIds, 'nodeId') as $nodeId) {
            if ($this->walk->sources($versionId, (string) $nodeId, CompensationPaths::PORT) !== []) {
                return true;
            }
        }

        return false;
    }
}
