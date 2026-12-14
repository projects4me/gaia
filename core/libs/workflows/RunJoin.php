<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A token reaching a join of a run (Process Platform — Workflow and BPM engine §3.2, §4.2): the token is marked
 * arrived, and once as many branches arrived as the join's mode needs (JoinMode) the arrived tokens are done and one
 * new token goes on from the join. A token that arrives after the join went on is absorbed: it is done, not
 * cancelled. A join goes on once per run (workflows have no loops).
 *
 * An arrival that does not take the join on is journaled as a step of its own, with the status `arrived` and the
 * arriving token, at the arriving job's sequence: the run's history shows it, and the sequence stays taken
 * (RunSequence::after sees it held by another token). The arrival that takes the join on is the join's step instead.
 *
 * The caller holds the run's row lock, so arrivals at one join are counted one job at a time.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunJoin
{
    /**
     * The journal status of an arrival at a join that did not take the join on.
     */
    public const ARRIVED = 'arrived';

    /**
     * @var RunTokens
     */
    private $tokens;

    /**
     * @var RunJournal
     */
    private $journal;

    /**
     * @param RunTokens  $tokens
     * @param RunJournal $journal
     */
    public function __construct(RunTokens $tokens, RunJournal $journal)
    {
        $this->tokens = $tokens;
        $this->journal = $journal;
    }

    /**
     * A token arrives at the join.
     *
     * @param  string $runId
     * @param  array  $join     The join node: id, config.
     * @param  int    $incoming How many edges lead into the join.
     * @param  array  $token    The arriving token: id.
     * @param  int    $sequence The arriving job's sequence.
     * @return array|null The token that goes on from the join (id, runId, nodeId, status); null when the join waits
     *                    for more branches or went on already.
     */
    public function arrive($runId, array $join, $incoming, array $token, $sequence)
    {
        $joinId = (string) $join['id'];
        if ($this->journal->tookStepAt($runId, $joinId)) {
            $this->tokens->move($token['id'], $joinId, TokenStatus::DONE);
            $this->journalArrival($runId, $join, $token['id'], $sequence, ['absorbed' => true]);

            return null;
        }
        $this->tokens->arrive($token['id'], $joinId);
        $arrived = $this->tokens->arrived($runId, $joinId);
        $config = isset($join['config']) && is_array($join['config']) ? $join['config'] : [];
        $needed = JoinMode::needed($config, $incoming);
        if (count($arrived) < $needed) {
            $this->journalArrival($runId, $join, $token['id'], $sequence, [
                'arrived' => count($arrived),
                'needed' => $needed,
            ]);

            return null;
        }
        foreach ($arrived as $tokenId) {
            $this->tokens->end($tokenId);
        }
        $id = $this->tokens->open($runId, $joinId, TokenStatus::ACTIVE, null, $joinId);

        return ['id' => $id, 'runId' => (string) $runId, 'nodeId' => $joinId, 'status' => TokenStatus::ACTIVE];
    }

    /**
     * Journals an arrival that did not take the join on.
     *
     * @param  string $runId
     * @param  array  $join
     * @param  string $tokenId
     * @param  int    $sequence
     * @param  array  $outputs
     * @return void
     */
    private function journalArrival($runId, array $join, $tokenId, $sequence, array $outputs)
    {
        $now = RunJournal::now();
        $this->journal->step($runId, [
            'tokenId' => $tokenId,
            'sequence' => (int) $sequence,
            'nodeId' => (string) $join['id'],
            'category' => NodeKindCatalog::FLOW,
            'kind' => NodeKindCatalog::JOIN,
            'status' => self::ARRIVED,
            'port' => null,
            'inputs' => [],
            'outputs' => $outputs,
            'error' => null,
            'startedAt' => $now,
            'finishedAt' => $now,
            'durationMs' => 0,
        ]);
    }
}
