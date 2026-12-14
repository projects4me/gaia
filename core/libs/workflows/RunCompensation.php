<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The compensations of a failed run (Workflows D-009; Process Platform — Workflow and BPM engine §3.1, §4.3, the saga
 * pattern orchestrated by the engine): each completed action step whose node has a `compensate` edge
 * (CompensationPaths) is undone by its compensation path, one after the other in reverse sequence order.
 *
 * A compensation runs as step jobs of a token of its own, opened at the path's first node; WorkflowStepJob takes its
 * steps while the run is compensating and, once the token ends (its path reached end, or a step failed), starts the
 * next compensation before the step it compensated. Nothing is stored about which step a compensation undoes: it is
 * the latest completed step at the node whose `compensate` edge leads to the token's first node, which only that edge
 * leads into.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunCompensation
{
    /**
     * The bound that takes in every step of a run (the largest sequence a step can have), for its first compensation.
     */
    public const ALL_STEPS = 2147483647;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var WorkflowWalk
     */
    private $walk;

    /**
     * @var RunTokens
     */
    private $tokens;

    /**
     * @var RunSequence
     */
    private $sequences;

    /**
     * @var WorkflowStepQueue
     */
    private $jobs;

    /**
     * @param AdapterInterface  $db        The connection of the job's transaction.
     * @param WorkflowWalk      $walk      Reads the graph of the version the run is pinned to.
     * @param RunTokens         $tokens
     * @param RunSequence       $sequences
     * @param WorkflowStepQueue $jobs
     */
    public function __construct(
        AdapterInterface $db,
        WorkflowWalk $walk,
        RunTokens $tokens,
        RunSequence $sequences,
        WorkflowStepQueue $jobs
    ) {
        $this->db = $db;
        $this->walk = $walk;
        $this->tokens = $tokens;
        $this->sequences = $sequences;
        $this->jobs = $jobs;
    }

    /**
     * Starts the run's next compensation: of its latest completed action step before the sequence whose node has a
     * `compensate` edge, a token opened at the path's first node with that node's step job queued.
     *
     * @param  string      $runId
     * @param  string      $versionId   The version the run is pinned to.
     * @param  int         $before      Only steps before this sequence are compensated.
     * @param  string|null $traceparent Carried to the compensation's step job.
     * @return bool False when no step before the sequence is left to compensate.
     */
    public function startNext($runId, $versionId, $before, $traceparent = null)
    {
        foreach ($this->completedActions($runId, $before) as $step) {
            $target = $this->walk->next($versionId, (string) $step['nodeId'], CompensationPaths::PORT);
            $node = $target === null ? null : $this->walk->node($versionId, $target);
            if ($node === null) {
                continue;
            }
            $tokenId = $this->tokens->open($runId, $target, TokenStatus::ACTIVE);
            $sequence = $this->sequences->next($runId);
            try {
                $this->jobs->queue(
                    $node['kind'],
                    $runId,
                    $target,
                    $sequence,
                    $sequence,
                    $traceparent,
                    $tokenId,
                    $node['config']
                );
            } catch (\InvalidArgumentException $unknown) {
                // A path whose first node cannot run fails, and the next compensation goes on.
                $this->tokens->end($tokenId, TokenStatus::FAILED);
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * The step a compensation token undoes, as journaled: the latest completed step at the node whose `compensate`
     * edge leads to the token's first node. Null when there is none (the graph does not lead there).
     *
     * @param  string $runId
     * @param  string $versionId
     * @param  string $tokenId
     * @param  string $nodeId    The node the token's job is at: its first node when it took no step yet.
     * @return array|null
     */
    public function compensatedStep($runId, $versionId, $tokenId, $nodeId)
    {
        $first = $this->db->fetchOne(
            'SELECT "nodeId" FROM workflow_run_steps WHERE "tokenId" = ? AND deleted = false'
            . ' ORDER BY sequence ASC LIMIT 1',
            Enum::FETCH_ASSOC,
            [(string) $tokenId]
        );
        $start = $first ? (string) $first['nodeId'] : (string) $nodeId;
        $sources = $this->walk->sources($versionId, $start, CompensationPaths::PORT);
        if ($sources === []) {
            return null;
        }
        $step = $this->db->fetchOne(
            'SELECT * FROM workflow_run_steps WHERE "runId" = ? AND "nodeId" = ? AND status = ? AND deleted = false'
            . ' ORDER BY sequence DESC LIMIT 1',
            Enum::FETCH_ASSOC,
            [(string) $runId, $sources[0], RunStatus::COMPLETED]
        );

        return $step ?: null;
    }

    /**
     * The run's completed action steps before a sequence, latest first.
     *
     * @param  string $runId
     * @param  int    $before
     * @return array[] nodeId, sequence
     */
    private function completedActions($runId, $before)
    {
        return $this->db->fetchAll(
            'SELECT "nodeId", sequence FROM workflow_run_steps WHERE "runId" = ? AND sequence < ? AND status = ?'
            . ' AND category = ? AND deleted = false ORDER BY sequence DESC',
            Enum::FETCH_ASSOC,
            [(string) $runId, (int) $before, RunStatus::COMPLETED, NodeKindCatalog::ACTION]
        );
    }
}
