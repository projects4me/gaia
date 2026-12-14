<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Completes a 'User task' (`outcome: done`, `values`): only its assignee,
 * or a project member holding its assigneeRole, may; the values must fit
 * the task's form and are written on the record as that user, under that
 * user's ACL, in the transaction that finishes the step and resumes the
 * run (UserReplies::completed).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class UserTaskCompletion
{
    /**
     * The fields a completion may carry besides the id.
     */
    private const FIELDS = ['id', 'status', 'outcome', 'values'];

    /**
     * @var UserReplies
     */
    private $replies;

    /**
     * @var WorkflowRecords
     */
    private $records;

    /**
     * @var ProjectMembers
     */
    private $members;

    /**
     * @var RecordWriteGuard
     */
    private $guard;

    /**
     * @param UserReplies      $replies
     * @param WorkflowRecords  $records
     * @param ProjectMembers   $members
     * @param RecordWriteGuard $guard
     */
    public function __construct(
        UserReplies $replies,
        WorkflowRecords $records,
        ProjectMembers $members,
        RecordWriteGuard $guard
    ) {
        $this->replies = $replies;
        $this->records = $records;
        $this->members = $members;
        $this->guard = $guard;
    }

    /**
     * @param  array  $step   The user task's step.
     * @param  string $userId The user completing it.
     * @param  array  $update outcome: done, values, and optionally status: finished.
     * @return void
     * @throws ActorStepRefusal
     */
    public function complete(array $step, $userId, array $update)
    {
        $unknown = array_diff(array_keys($update), self::FIELDS);
        if ($unknown) {
            throw new ActorStepRefusal(
                'A user task is completed with outcome and values only: not ' . implode(', ', $unknown) . '.',
                422
            );
        }
        if ($step['status'] !== ActorStepStatus::PENDING) {
            throw new ActorStepRefusal("Actor step {$step['id']} is not pending.", 409);
        }
        if (!$this->mayComplete($step, (string) $userId)) {
            throw new ActorStepRefusal('Only the task\'s assignee can complete it.', 403);
        }
        if (!isset($update['outcome']) || $update['outcome'] !== UserTaskActor::DONE) {
            throw new ActorStepRefusal('Send outcome: ' . UserTaskActor::DONE . ' to complete the task.', 422);
        }
        if (isset($update['status']) && $update['status'] !== ActorStepStatus::FINISHED) {
            throw new ActorStepRefusal('Completing a task sets status finished, or leaves it out.', 422);
        }

        $values = UserTaskForm::fromJson(isset($step['form']) ? $step['form'] : null)
            ->values(array_key_exists('values', $update) ? $update['values'] : []);
        $completed = $this->replies->completed($step, $userId, $values, function () use ($step, $values, $userId) {
            $this->write($step, $values, (string) $userId);
        });
        if (!$completed) {
            throw new ActorStepRefusal("Actor step {$step['id']} is not pending.", 409);
        }
    }

    /**
     * Writes the values on the task's record as the completing user, after
     * checking them against that user's ACL; it runs inside the settle
     * transaction, so a refusal rolls the completion back.
     *
     * @param  array  $step
     * @param  array  $values
     * @param  string $userId
     * @return void
     * @throws ActorStepRefusal
     */
    private function write(array $step, array $values, $userId)
    {
        $record = $this->records->find((string) $step['entityType'], (string) $step['entityId']);
        if ($record === null) {
            throw new ActorStepRefusal("The task's {$step['entityType']} {$step['entityId']} no longer exists.", 409);
        }
        if (!$values) {
            return;
        }
        $this->guard->assertMayUpdate($this->records->modelName($record), (string) $step['entityId'], $values);
        try {
            $this->records->update($record, $values, $userId);
        } catch (WorkflowStepException $e) {
            throw new ActorStepRefusal($e->getMessage(), 422);
        }
    }

    /**
     * @param  array  $step
     * @param  string $userId
     * @return bool
     */
    private function mayComplete(array $step, $userId)
    {
        if ((string) $step['actorUserId'] === $userId) {
            return true;
        }

        return !empty($step['assigneeRole']) && !empty($step['projectId'])
            && $this->members->holdsRole((string) $step['projectId'], $userId, (string) $step['assigneeRole']);
    }
}
