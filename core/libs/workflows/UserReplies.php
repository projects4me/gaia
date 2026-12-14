<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Exception\Conflict;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * Answers the 'Ask a user' steps waiting on a record: a comment there by
 * the user who was asked takes the 'replied' output, with the reply as
 * {step.reply}; reassigning the record takes the 'reassigned' output, with
 * the new assignee as {step.assigneeId}. Completing a 'User task' takes
 * its 'done' output (see UserTaskCompletion).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class UserReplies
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
     * @var JobQueue|null Cancels a step's deadline timer with its answer; built on first use when null.
     */
    private $jobs;

    /**
     * @param ActorSteps         $steps
     * @param WaitingStepResumer $resumer
     * @param JobQueue|null      $jobs
     */
    public function __construct(ActorSteps $steps, WaitingStepResumer $resumer, ?JobQueue $jobs = null)
    {
        $this->steps = $steps;
        $this->resumer = $resumer;
        $this->jobs = $jobs;
    }

    /**
     * Refuses a comment by a user whose question on the record timed out, while nobody has commented there since.
     *
     * @param  string $relatedTo The commented record's type.
     * @param  string $relatedId
     * @param  string $userId    Who is writing.
     * @return void
     * @throws Conflict
     */
    public function refuseLate($relatedTo, $relatedId, $userId)
    {
        $step = $this->steps->timedOutUnanswered($relatedTo, $relatedId, $userId);
        if ($step !== null) {
            throw new Conflict("The question on this record timed out at {$step['finishedAt']} UTC; it can no longer be answered.");
        }
    }

    /**
     * A comment was added to a record.
     *
     * @param  string $relatedTo The commented record's type, e.g. issue.
     * @param  string $relatedId
     * @param  string $userId    Who wrote it.
     * @param  string $commentId
     * @param  string $text
     * @return int The steps answered.
     */
    public function commented($relatedTo, $relatedId, $userId, $commentId, $text)
    {
        $answered = 0;
        foreach ($this->steps->waitingOn($relatedTo, $relatedId) as $step) {
            if ((string) $step['actorUserId'] !== (string) $userId) {
                continue;
            }
            $answered += $this->answer($step, AskUserActor::REPLIED, [
                'userId' => (string) $userId,
                'replyId' => (string) $commentId,
                'reply' => (string) $text,
            ]);
        }

        return $answered;
    }

    /**
     * A record's assignee changed.
     *
     * @param  string $entityType e.g. issue.
     * @param  string $entityId
     * @param  string $assigneeId The new assignee.
     * @return int The steps answered.
     */
    public function reassigned($entityType, $entityId, $assigneeId)
    {
        $answered = 0;
        foreach ($this->steps->waitingOn($entityType, $entityId) as $step) {
            $answered += $this->answer($step, AskUserActor::REASSIGNED, ['assigneeId' => (string) $assigneeId]);
        }

        return $answered;
    }

    /**
     * A user completed a 'User task' with its form's values: `$write` writes
     * them on the record, in the same transaction that finishes the step (now
     * the completing user's) and resumes the run by `done`, with the user as
     * {step.userId} and the values as {step.values}.
     *
     * @param  array    $step
     * @param  string   $userId Who completed it.
     * @param  array    $values The form's values, checked already.
     * @param  callable $write  Writes the values on the record; what it throws rolls the completion back.
     * @return bool False when the step was answered already.
     */
    public function completed(array $step, $userId, array $values, callable $write)
    {
        return $this->answer(
            $step,
            UserTaskActor::DONE,
            ['userId' => (string) $userId, 'values' => $values],
            ['actorUserId' => (string) $userId],
            $write
        ) === 1;
    }

    /**
     * @param  array         $step
     * @param  string        $port
     * @param  array         $outputs
     * @param  array         $columns More of the step's columns to set.
     * @param  callable|null $first   Run in the transaction before the resume.
     * @return int 1 when this call answered the step, 0 when another did.
     */
    private function answer(array $step, $port, array $outputs, array $columns = [], ?callable $first = null)
    {
        $won = $this->steps->settle($step['id'], [ActorStepStatus::PENDING], $columns + [
            'status' => ActorStepStatus::FINISHED,
            'outcome' => $port,
            'comment' => isset($outputs['reply']) ? $outputs['reply'] : null,
            'finishedAt' => RunJournal::now(),
        ], function () use ($step, $port, $outputs, $first) {
            if ($first !== null) {
                $first();
            }
            if (!empty($step['finishBy'])) {
                $this->jobs()->cancelLive(AgentStepTimers::key($step['id'], 'finish'));
            }
            $this->resumer->resume($step['id'], $port, $outputs);
        });

        return $won ? 1 : 0;
    }

    /**
     * @return JobQueue
     */
    private function jobs()
    {
        if ($this->jobs === null) {
            $this->jobs = new PostgresJobQueue(
                \Phalcon\Di\Di::getDefault()->getShared('db'),
                RuntimeConfig::fromSettings()
            );
        }

        return $this->jobs;
    }
}
