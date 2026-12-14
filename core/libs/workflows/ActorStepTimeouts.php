<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Times out a 'Run agent' step whose deadline timer fired (AgentStepTimers): a step still not claimed at its claim
 * deadline, or not finished at its finish deadline, takes the 'failed' output and its run is resumed by it. A step
 * that moved on in the meantime (claimed before the claim deadline, reported, timed out already) is left as it is.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ActorStepTimeouts
{
    /**
     * The port a timed-out step takes, by actor kind.
     */
    private const PORTS = [
        RunAgentActor::KIND => RunAgentActor::TIMEOUT_OUTCOME,
        AskUserActor::KIND => AskUserActor::TIMEOUT,
        UserTaskActor::KIND => UserTaskActor::TIMEOUT,
    ];

    /**
     * @var ActorSteps
     */
    private $steps;

    /**
     * @var WaitingStepResumer
     */
    private $resumer;

    /**
     * @param ActorSteps         $steps
     * @param WaitingStepResumer $resumer
     */
    public function __construct(ActorSteps $steps, WaitingStepResumer $resumer)
    {
        $this->steps = $steps;
        $this->resumer = $resumer;
    }

    /**
     * The claim deadline passed: times the step out when its runtime has not claimed it.
     *
     * @param  string             $stepId
     * @param  \DateTimeInterface $at
     * @return bool Whether this call timed the step out.
     */
    public function claimDeadline($stepId, \DateTimeInterface $at)
    {
        return $this->timeOut($stepId, [ActorStepStatus::PENDING], $at);
    }

    /**
     * The finish deadline passed: times the step out when the agent has not reported.
     *
     * @param  string             $stepId
     * @param  \DateTimeInterface $at
     * @return bool Whether this call timed the step out.
     */
    public function finishDeadline($stepId, \DateTimeInterface $at)
    {
        return $this->timeOut($stepId, [ActorStepStatus::PENDING, ActorStepStatus::CLAIMED], $at);
    }

    /**
     * Times the step out and queues its resume, in one transaction (the caller's when one is open).
     *
     * @param  string             $stepId
     * @param  string[]           $from The states it may still be in.
     * @param  \DateTimeInterface $at
     * @return bool
     */
    private function timeOut($stepId, array $from, \DateTimeInterface $at)
    {
        // Settled only from the state just read, so a claim or report in the meantime wins. When the settle loses to
        // a move that is still in $from (pending -> claimed under the finish deadline), it reads again: this timer
        // is the step's last one.
        do {
            $step = $this->steps->find($stepId);
            if ($step === null || !isset(self::PORTS[$step['kind']]) || !in_array($step['status'], $from, true)
                || ($step['kind'] !== RunAgentActor::KIND && empty($step['finishBy']))
            ) {
                return false;
            }
            if ($this->settle($step, $at)) {
                return true;
            }
            $from = array_values(array_diff($from, [$step['status']]));
        } while ($from !== []);

        return false;
    }

    /**
     * @param  array              $step The step as just read.
     * @param  \DateTimeInterface $at
     * @return bool Whether the step was still in the state read.
     */
    private function settle(array $step, \DateTimeInterface $at)
    {
        $port = self::PORTS[$step['kind']];
        $comment = $step['kind'] === UserTaskActor::KIND
            ? "The task was not completed by {$step['finishBy']} UTC."
            : ($step['kind'] === AskUserActor::KIND
            ? "The user did not reply by {$step['finishBy']} UTC."
            : ($step['status'] === ActorStepStatus::PENDING
            ? "The agent's runtime did not claim the step by {$step['claimBy']} UTC."
            : "The agent did not report by {$step['finishBy']} UTC."));

        return $this->steps->settle(
            $step['id'],
            [$step['status']],
            [
                'status' => ActorStepStatus::TIMED_OUT,
                'outcome' => $port,
                'comment' => $comment,
                'finishedAt' => gmdate('Y-m-d H:i:s', $at->getTimestamp()),
            ],
            function () use ($step, $comment, $port) {
                $this->resumer->resume($step['id'], $port, [
                    'outcome' => $port,
                    'comment' => $comment,
                    'timedOut' => true,
                ]);
            }
        );
    }
}
