<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The tokens of workflow runs (Process Platform — Workflow and BPM engine §3.2): one per active branch of a run, in
 * run_tokens (Runtoken, Workflows D-004), with the statuses of TokenStatus. A step job advances one token
 * (WorkflowStepJob), a resume takes a waiting token on (WorkflowResumeJob), a cancel ends them all
 * (RunCancellation). Where the run stands follows from its tokens (runStatus): running while one is active, waiting
 * while every live token waits, completed when none remains. Joins (TokenStatus::ARRIVED) are not wired yet.
 *
 * A run started before tokens existed has none: the first job that needs its token adopts the run, opening one token
 * and stamping it on the run's journal steps that carry no token (adopt). RunTokenBackfill adopts the live runs at
 * worker start.
 *
 * Callers hold the run's row lock (or are the transaction that started the run), so the tokens of one run change
 * one job at a time.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunTokens
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The connection of the caller's transaction.
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Opens a token of the run at a node.
     *
     * @param  string $runId
     * @param  string $nodeId
     * @param  string $status TokenStatus::ACTIVE or WAITING.
     * @return string The token's id.
     */
    public function open($runId, $nodeId, $status = TokenStatus::ACTIVE)
    {
        $id = create_guid();
        $now = RunJournal::now();
        $this->db->execute(
            'INSERT INTO run_tokens (id, "runId", "nodeId", status, "parentTokenId", "joinNodeId", "dateCreated",'
            . ' "dateModified", deleted) VALUES (?, ?, ?, ?, NULL, NULL, ?, ?, false)',
            [$id, (string) $runId, (string) $nodeId, (string) $status, $now, $now]
        );

        return $id;
    }

    /**
     * The token a job of the run works on: the one it names, or (a job queued before tokens, or a run started before
     * them) the run's live token. A run with no live token is adopted (the caller found the run live, and its row is
     * what counts): a token is opened at the node with the status given, and the run's journal steps without a token
     * are stamped with it.
     *
     * @param  string      $runId
     * @param  string|null $tokenId
     * @param  string      $nodeId The node the run is at, for a run adopted.
     * @param  string      $status The status of a token opened for a run adopted.
     * @return array|null id, runId, nodeId, status; null when the token named is not the run's, or (none named) the
     *                    run's tokens have all ended: a run that had tokens is never adopted again.
     */
    public function adopt($runId, $tokenId, $nodeId, $status = TokenStatus::ACTIVE)
    {
        if ($tokenId !== null && $tokenId !== '') {
            return $this->token($runId, $tokenId);
        }
        $live = $this->find($runId, null);
        if ($live !== null) {
            return $live;
        }
        if ($this->hasAny($runId)) {
            return null;
        }
        $id = $this->open($runId, $nodeId, $status);
        $this->db->execute(
            'UPDATE workflow_run_steps SET "tokenId" = ? WHERE "runId" = ? AND "tokenId" IS NULL',
            [$id, (string) $runId]
        );

        return ['id' => $id, 'runId' => (string) $runId, 'nodeId' => (string) $nodeId, 'status' => $status];
    }

    /**
     * The token a job of the run works on, without writing anything: the one it names, or the run's live token.
     *
     * @param  string      $runId
     * @param  string|null $tokenId
     * @return array|null id, runId, nodeId, status; null when the token named is not the run's, or (none named) the
     *                    run has no live token.
     */
    public function find($runId, $tokenId)
    {
        if ($tokenId !== null && $tokenId !== '') {
            return $this->token($runId, $tokenId);
        }
        $tokens = $this->db->fetchAll(
            'SELECT id, "runId", "nodeId", status FROM run_tokens WHERE "runId" = ? AND deleted = false'
            . ' ORDER BY "dateCreated", id',
            Enum::FETCH_ASSOC,
            [(string) $runId]
        );
        foreach ($tokens as $token) {
            if (self::isLive($token['status'])) {
                return $token;
            }
        }

        return null;
    }

    /**
     * Whether the run ever had a token: a run without one was started before tokens and is adopted.
     *
     * @param  string $runId
     * @return bool
     */
    public function hasAny($runId)
    {
        return (bool) $this->db->fetchColumn(
            'SELECT 1 FROM run_tokens WHERE "runId" = ? AND deleted = false LIMIT 1',
            [(string) $runId]
        );
    }

    /**
     * Moves the token to a node with a status: TokenStatus::ACTIVE at the node its next step takes, WAITING at the
     * node of its waiting step.
     *
     * @param  string $tokenId
     * @param  string $nodeId
     * @param  string $status
     * @return void
     */
    public function move($tokenId, $nodeId, $status)
    {
        $this->db->execute(
            'UPDATE run_tokens SET "nodeId" = ?, status = ?, "dateModified" = ? WHERE id = ?',
            [(string) $nodeId, (string) $status, RunJournal::now(), (string) $tokenId]
        );
    }

    /**
     * Ends the token: its branch reached an end (TokenStatus::DONE).
     *
     * @param  string $tokenId
     * @param  string $status
     * @return void
     */
    public function end($tokenId, $status = TokenStatus::DONE)
    {
        $this->db->execute(
            'UPDATE run_tokens SET status = ?, "dateModified" = ? WHERE id = ?',
            [(string) $status, RunJournal::now(), (string) $tokenId]
        );
    }

    /**
     * Ends every live token of the run, when the run fails or is cancelled.
     *
     * @param  string $runId
     * @param  string $status TokenStatus::FAILED or CANCELLED.
     * @return void
     */
    public function endAll($runId, $status)
    {
        $this->db->execute(
            'UPDATE run_tokens SET status = ?, "dateModified" = ? WHERE "runId" = ? AND deleted = false'
            . ' AND status IN (?, ?)',
            [(string) $status, RunJournal::now(), (string) $runId, TokenStatus::ACTIVE, TokenStatus::WAITING]
        );
    }

    /**
     * Where the run stands by its tokens: RunStatus::RUNNING while one is active, WAITING while every live token
     * waits, COMPLETED when none is live and one is done (or the run has none); FAILED or CANCELLED when its tokens
     * all ended that way.
     *
     * @param  string $runId
     * @return string
     */
    public function runStatus($runId)
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) FILTER (WHERE status = ?) AS active, COUNT(*) FILTER (WHERE status = ?) AS waiting,'
            . ' COUNT(*) FILTER (WHERE status = ?) AS done, COUNT(*) FILTER (WHERE status = ?) AS failed,'
            . ' COUNT(*) FILTER (WHERE status = ?) AS cancelled FROM run_tokens WHERE "runId" = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [
                TokenStatus::ACTIVE,
                TokenStatus::WAITING,
                TokenStatus::DONE,
                TokenStatus::FAILED,
                TokenStatus::CANCELLED,
                (string) $runId,
            ]
        );
        if ((int) ($row['active'] ?? 0) > 0) {
            return RunStatus::RUNNING;
        }
        if ((int) ($row['waiting'] ?? 0) > 0) {
            return RunStatus::WAITING;
        }
        if ((int) ($row['done'] ?? 0) === 0 && (int) ($row['failed'] ?? 0) > 0) {
            return RunStatus::FAILED;
        }
        if ((int) ($row['done'] ?? 0) === 0 && (int) ($row['cancelled'] ?? 0) > 0) {
            return RunStatus::CANCELLED;
        }

        return RunStatus::COMPLETED;
    }

    /**
     * How many live (active or waiting) tokens the run has.
     *
     * @param  string $runId
     * @return int
     */
    public function liveCount($runId)
    {
        return (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM run_tokens WHERE "runId" = ? AND deleted = false AND status IN (?, ?)',
            [(string) $runId, TokenStatus::ACTIVE, TokenStatus::WAITING]
        );
    }

    /**
     * The run's active tokens, oldest first.
     *
     * @param  string $runId
     * @return array[] id, runId, nodeId, status.
     */
    public function active($runId)
    {
        return $this->db->fetchAll(
            'SELECT id, "runId", "nodeId", status FROM run_tokens WHERE "runId" = ? AND deleted = false AND status = ?'
            . ' ORDER BY "dateCreated", id',
            Enum::FETCH_ASSOC,
            [(string) $runId, TokenStatus::ACTIVE]
        );
    }

    /**
     * @param  string $status
     * @return bool Whether a token with this status is live (active or waiting).
     */
    public static function isLive($status)
    {
        return $status === TokenStatus::ACTIVE || $status === TokenStatus::WAITING;
    }

    /**
     * @param  string $runId
     * @param  string $tokenId
     * @return array|null
     */
    private function token($runId, $tokenId)
    {
        $row = $this->db->fetchOne(
            'SELECT id, "runId", "nodeId", status FROM run_tokens WHERE id = ? AND "runId" = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [(string) $tokenId, (string) $runId]
        );

        return $row ?: null;
    }
}
