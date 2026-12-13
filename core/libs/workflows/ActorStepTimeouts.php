<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Times out the 'Run agent' steps not claimed or not finished in time: each
 * one takes the 'failed' output. Also takes on the runs whose actor step
 * was answered but whose resume did not happen (the process died, the
 * database failed): their answer is handed to the engine again. Run every
 * minute (`php cli.php workflow timeouts`).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ActorStepTimeouts
{
    /**
     * @var ActorSteps
     */
    private $steps;

    /**
     * @var WaitingStepResumer
     */
    private $resumer;

    /**
     * @var RunJournal
     */
    private $journal;

    /**
     * Seconds an answered step is left to its own resume before it is retried.
     */
    public const RETRY_AFTER = 60;

    /**
     * @param ActorSteps         $steps
     * @param WaitingStepResumer $resumer
     * @param RunJournal|null    $journal
     */
    public function __construct(ActorSteps $steps, WaitingStepResumer $resumer, ?RunJournal $journal = null)
    {
        $this->steps = $steps;
        $this->resumer = $resumer;
        $this->journal = $journal ?: new RunJournal();
    }

    /**
     * Hands the answers that never reached the engine to it again.
     *
     * @param  \DateTimeInterface $at
     * @return int The runs taken on.
     */
    public function retry(\DateTimeInterface $at)
    {
        $before = gmdate('Y-m-d H:i:s', $at->getTimestamp() - self::RETRY_AFTER);
        $retried = 0;
        $failed = [];
        foreach ($this->steps->answered($this->journal->waitingActorStepIds(), $before) as $step) {
            $outputs = $step['kind'] === RunAgentActor::KIND
                ? ['outcome' => $step['outcome'], 'comment' => $step['comment']]
                : ['reply' => $step['comment']];
            try {
                $this->resumer->resume($step['id'], (string) $step['outcome'], $outputs);
                $retried++;
            } catch (\Throwable $error) {
                $failed[] = $error;
            }
        }
        $this->throwFailed($failed, 'resumed again');

        return $retried;
    }

    /**
     * @param  \DateTimeInterface $at
     * @return int The steps timed out.
     */
    public function run(\DateTimeInterface $at)
    {
        $now = gmdate('Y-m-d H:i:s', $at->getTimestamp());
        $timedOut = 0;
        $failed = [];
        foreach ($this->steps->overdue($now) as $step) {
            $comment = $step['status'] === ActorStepStatus::PENDING
                ? "The agent's runtime did not claim the step by {$step['claimBy']} UTC."
                : "The agent did not report by {$step['finishBy']} UTC.";
            try {
                $won = $this->settleTimedOut($step, $comment, $now);
            } catch (\Throwable $error) {
                // Nothing of this step committed; the next sweep tries it again, the others go on.
                $failed[] = $error;
                continue;
            }
            if ($won) {
                // Not reported or timed out by someone else in the meantime.
                $timedOut++;
            }
        }
        $this->throwFailed($failed, 'timed out');

        return $timedOut;
    }

    /**
     * Times the step out and queues its resume, in one transaction.
     *
     * @param  array  $step
     * @param  string $comment
     * @param  string $now
     * @return bool Whether this call timed it out.
     */
    private function settleTimedOut(array $step, $comment, $now)
    {
        return $this->steps->settle(
            $step['id'],
            [ActorStepStatus::PENDING, ActorStepStatus::CLAIMED],
            [
                'status' => ActorStepStatus::TIMED_OUT,
                'outcome' => RunAgentActor::TIMEOUT_OUTCOME,
                'comment' => $comment,
                'finishedAt' => $now,
            ],
            function () use ($step, $comment) {
                $this->resumer->resume($step['id'], RunAgentActor::TIMEOUT_OUTCOME, [
                    'outcome' => RunAgentActor::TIMEOUT_OUTCOME,
                    'comment' => $comment,
                    'timedOut' => true,
                ]);
            }
        );
    }

    /**
     * Throws once the sweep is over when some steps failed, so one bad step
     * neither stops the others nor goes unseen.
     *
     * @param  \Throwable[] $failed
     * @param  string       $what
     * @return void
     * @throws \RuntimeException With the first failure as previous.
     */
    private function throwFailed(array $failed, $what)
    {
        if ($failed !== []) {
            throw new \RuntimeException(
                count($failed) . " step(s) could not be {$what}: " . $failed[0]->getMessage(),
                0,
                $failed[0]
            );
        }
    }
}
