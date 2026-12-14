<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Hands out the step sequences of a workflow run from its counter (workflow_runs.lastSequence), so the step key
 * (runId, sequence) stays unique while several tokens of the run take steps. A step of a run's only live token goes
 * on at the sequence after its own (after), unless a branch that has since ended journaled a step there: a step job
 * run again queues the same key as the first time, which the queue's idempotency key and the journal make a no-op.
 * The caller holds the run's
 * row lock; the counter moves with the caller's transaction, so a job rolled back hands its sequence out again.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunSequence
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
     * The run's next step sequence: one more than the highest handed out or journaled (a run started before the
     * counter has only its journal).
     *
     * @param  string $runId
     * @return int
     */
    public function next($runId)
    {
        return $this->bump($runId, null);
    }

    /**
     * The sequence after a step's own, recorded on the counter, for a step of the run's only live token; the run's
     * next sequence when another token (a branch since ended) journaled a step at that one.
     *
     * @param  string      $runId
     * @param  int         $sequence The step's own sequence.
     * @param  string|null $tokenId  The token taking the step.
     * @return int
     */
    public function after($runId, $sequence, $tokenId = null)
    {
        $holder = $this->db->fetchOne(
            'SELECT "tokenId" FROM workflow_run_steps WHERE "runId" = ? AND sequence = ? LIMIT 1',
            Enum::FETCH_ASSOC,
            [(string) $runId, (int) $sequence + 1]
        );
        if ($holder && (string) ($holder['tokenId'] ?? '') !== (string) $tokenId) {
            return $this->next($runId);
        }

        return $this->bump($runId, (int) $sequence + 1);
    }

    /**
     * Moves the counter to the sequence given (never back), or one past the highest handed out or journaled.
     *
     * @param  string   $runId
     * @param  int|null $sequence
     * @return int The sequence handed out.
     */
    private function bump($runId, $sequence)
    {
        if ($sequence !== null) {
            $this->db->execute(
                'UPDATE workflow_runs SET "lastSequence" = GREATEST(COALESCE("lastSequence", 0), ?) WHERE id = ?',
                [(int) $sequence, (string) $runId]
            );

            return (int) $sequence;
        }
        $row = $this->db->fetchOne(
            'UPDATE workflow_runs SET "lastSequence" = GREATEST(COALESCE("lastSequence", 0),'
            . ' (SELECT COALESCE(MAX(s.sequence), 0) FROM workflow_run_steps s WHERE s."runId" = workflow_runs.id)) + 1'
            . ' WHERE id = ? RETURNING "lastSequence"',
            Enum::FETCH_ASSOC,
            [(string) $runId]
        );

        return (int) ($row['lastSequence'] ?? 0);
    }
}
