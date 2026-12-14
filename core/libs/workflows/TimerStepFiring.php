<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Fires a timer step whose workflow.timer job came due (Clock D-007): a step still waiting, in a run still waiting,
 * is resumed on its `done` port (WaitingStepResumer), with the time it fired added to its outputs. A step that no
 * longer waits (resumed already, or its run cancelled or gone) is left alone, so a timer job run again resumes nothing
 * twice; the resume is keyed by the step too (QueuedStepResumer).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TimerStepFiring
{
    /**
     * @var RunJournal
     */
    private $journal;

    /**
     * @var WaitingStepResumer
     */
    private $resumer;

    /**
     * @param RunJournal         $journal
     * @param WaitingStepResumer $resumer
     */
    public function __construct(RunJournal $journal, WaitingStepResumer $resumer)
    {
        $this->journal = $journal;
        $this->resumer = $resumer;
    }

    /**
     * Resumes the step on `done` when it still waits.
     *
     * @param  string             $stepId
     * @param  \DateTimeInterface $at
     * @return bool Whether the step was resumed.
     */
    public function fire($stepId, \DateTimeInterface $at)
    {
        $waiting = $this->journal->waitingStep($stepId);
        if ($waiting === null || $waiting['step']['category'] !== NodeKindCatalog::TIMER) {
            return false;
        }
        $this->resumer->resume($stepId, NodeKindCatalog::TIMER_PORT, ['firedAt' => gmdate('Y-m-d H:i:s', $at->getTimestamp())]);

        return true;
    }
}
