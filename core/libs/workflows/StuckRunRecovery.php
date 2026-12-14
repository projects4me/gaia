<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\ClockRecovery;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Finds runs stuck in running and takes them on again (Runtime D-008): a run
 * is stuck when it is running, has no queued or leased job, has no waiting
 * step (a run waiting on an actor or a timer is not running at all), and
 * neither it nor any of its steps changed for QUIET_SECONDS (so an inline
 * walk in progress is left alone). Its last step in the journal is
 * queued again as a workflow.step job with the step's own key (runId:sequence):
 * WorkflowStepJob finds the step journaled and goes on from it without
 * carrying it out again. A run with no step yet gets its trigger node at
 * sequence 1. A run whose newest step job is dead fails instead, with the
 * job's last error, rather than being retried without end.
 *
 * Called on clock ticks after the lease reap. Each pass is one transaction
 * holding the transaction-scoped advisory try-lock p4m_jobs.run_recovery, so
 * of many workers woken by one tick one recovers; the stuck runs are locked
 * FOR UPDATE SKIP LOCKED, so a run a step job holds is left to it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StuckRunRecovery implements ClockRecovery
{
    /**
     * The name of the advisory lock only one recovery holds at a time.
     */
    public const LOCK_NAME = PostgresJobQueue::CHANNEL . '.run_recovery';

    /**
     * How long a run and its steps must be unchanged before it counts as stuck.
     */
    public const QUIET_SECONDS = 300;

    /**
     * How many runs one pass recovers at most; the rest wait for the next tick.
     */
    public const BATCH_SIZE = 50;

    /**
     * A recovered run whose step was queued again.
     */
    public const QUEUED = 'queued';

    /**
     * A recovered run that was failed.
     */
    public const FAILED = 'failed';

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
     * @var RunJournal
     */
    private $journal;

    /**
     * @param AdapterInterface         $db      Gaia's shared `db` (the worker's work connection), outside any transaction.
     * @param JobQueue                 $jobs    Queues on the same connection.
     * @param WorkflowGraphSource|null $versions The graphs of the versions runs are pinned to.
     * @param RunJournal|null          $journal
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?WorkflowGraphSource $versions = null,
        ?RunJournal $journal = null
    ) {
        $this->db = $db;
        $this->steps = new WorkflowStepQueue($jobs);
        $this->walk = new WorkflowWalk($versions ?: new WorkflowVersionGraph());
        $this->journal = $journal ?: new RunJournal();
    }

    /**
     * Recovers the stuck runs, in one transaction.
     *
     * @param  \DateTimeInterface|null $at Now by default.
     * @return array[] The runs recovered: id and how (QUEUED or FAILED); none when another worker holds the lock.
     * @throws \LogicException When a transaction is open on the connection.
     */
    public function recover(?\DateTimeInterface $at = null)
    {
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('The run recovery commits its own transaction; call it outside one.');
        }
        $cutoff = gmdate('Y-m-d H:i:s', ($at ? $at->getTimestamp() : time()) - self::QUIET_SECONDS);

        $this->db->begin();
        try {
            $recovered = [];
            if ($this->locked()) {
                foreach ($this->stuck($cutoff) as $run) {
                    $recovered[] = ['id' => $run['id'], 'status' => $this->takeOn($run)];
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $recovered;
    }

    /**
     * Queues the run's last step again, or its first, or fails it.
     *
     * @param  array $run id, workflowId, workflowVersionId, triggerNodeId.
     * @return string QUEUED or FAILED.
     */
    private function takeOn(array $run)
    {
        $sequence = $this->journal->lastSequence($run['id']);
        $step = $sequence > 0 ? $this->journal->stepAt($run['id'], $sequence) : null;
        if ($step === null) {
            $versionId = (string) ($run['workflowVersionId'] ?? '');
            if ($versionId === '') {
                return $this->fail($run['id'], RunRefusals::NOT_PINNED);
            }
            // The first step is the trigger node of the version the run is pinned to.
            $node = $this->walk->node($versionId, (string) $run['triggerNodeId']);
            if ($node === null) {
                return $this->fail($run['id'], "Node {$run['triggerNodeId']} is not in the workflow.");
            }
            list($kind, $nodeId, $sequence, $first) = [$node['kind'], $node['id'], 1, 1];
        } else {
            list($kind, $nodeId, $first) = [$step['kind'], $step['nodeId'], $this->walkStart($run['id'], $sequence)];
        }

        $dead = $this->deadLastJob($run['id']);
        if ($dead !== null) {
            return $this->fail($run['id'], "The job of step {$dead['sequence']} is dead: {$dead['lastError']}");
        }
        try {
            $this->steps->queue($kind, $run['id'], $nodeId, $sequence, $first);
        } catch (\InvalidArgumentException $unknown) {
            return $this->fail($run['id'], $unknown->getMessage());
        }

        return self::QUEUED;
    }

    /**
     * The sequence the walk that took the step started at (see
     * WorkflowStepJob): the step itself when it is an answered actor step or
     * a timer step its timer fired (outputs `firedAt`; a resume starts a new
     * walk after it, WorkflowResumeJob), the one after the last such step
     * before it, or 1. A timer whose time had passed went on in the same walk.
     *
     * @param  string $runId
     * @param  int    $sequence
     * @return int
     */
    private function walkStart($runId, $sequence)
    {
        $answered = $this->db->fetchColumn(
            'SELECT MAX(sequence) FROM workflow_run_steps WHERE "runId" = ? AND sequence <= ?'
            . ' AND (category = ? OR (category = ? AND "outputs"::text LIKE ?)) AND status = ? AND deleted = false',
            [
                (string) $runId,
                (int) $sequence,
                NodeKindCatalog::ACTOR,
                NodeKindCatalog::TIMER,
                '%"firedAt"%',
                RunStatus::COMPLETED,
            ]
        );
        if ($answered === null || $answered === false) {
            return 1;
        }

        return (int) $answered === (int) $sequence ? (int) $sequence : (int) $answered + 1;
    }

    /**
     * The run's newest step job when it is dead: the step it was for (the one
     * after the last journaled step, as a step and the job for the next one
     * commit together) and its last error. Null when the newest job is not
     * dead, so a dead job a later job replaced does not fail the run.
     *
     * @param  string $runId
     * @return array|null sequence, lastError.
     */
    private function deadLastJob($runId)
    {
        $row = $this->db->fetchOne(
            'SELECT status, "idempotencyKey", "lastError" FROM jobs WHERE "runId" = ? AND kind = ?'
            . ' ORDER BY "createdAt" DESC, id DESC LIMIT 1',
            Enum::FETCH_ASSOC,
            [(string) $runId, WorkflowStepJob::KIND]
        );
        if (!$row || $row['status'] !== 'dead') {
            return null;
        }
        $key = (string) $row['idempotencyKey'];

        return [
            'sequence' => substr($key, strrpos($key, ':') + 1),
            'lastError' => (string) $row['lastError'],
        ];
    }

    /**
     * @param  string $runId
     * @param  string $error
     * @return string FAILED
     */
    private function fail($runId, $error)
    {
        $this->journal->finish($runId, RunStatus::FAILED, $error);

        return self::FAILED;
    }

    /**
     * @return bool Whether this transaction took the recovery's lock.
     */
    private function locked()
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 AS locked WHERE pg_try_advisory_xact_lock(hashtext(?))',
            Enum::FETCH_ASSOC,
            [self::LOCK_NAME]
        );
    }

    /**
     * The stuck runs, oldest first, locked for this transaction.
     *
     * @param  string $cutoff Runs and steps changed after it are not stuck.
     * @return array[] id, workflowId, workflowVersionId, triggerNodeId.
     */
    private function stuck($cutoff)
    {
        return $this->db->fetchAll(
            'SELECT r.id, r."workflowId", r."workflowVersionId", r."triggerNodeId" FROM workflow_runs r'
            . ' WHERE r.status = ? AND r.deleted = false AND COALESCE(r."dateModified", r."dateCreated") < ?'
            . ' AND NOT EXISTS (SELECT 1 FROM jobs j WHERE j."runId" = r.id AND j.status IN (\'queued\', \'leased\'))'
            . ' AND NOT EXISTS (SELECT 1 FROM workflow_run_steps s WHERE s."runId" = r.id AND s.deleted = false'
            . ' AND (s.status = ? OR COALESCE(s."dateModified", s."dateCreated") >= ?))'
            . ' ORDER BY r."dateCreated", r.id LIMIT ' . self::BATCH_SIZE
            . ' FOR UPDATE OF r SKIP LOCKED',
            Enum::FETCH_ASSOC,
            [RunStatus::RUNNING, $cutoff, RunStatus::WAITING, $cutoff]
        );
    }
}
