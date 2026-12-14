<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * Escalates a 'User task' that is still pending at its deadline by reassigning or notifying (UserTaskEscalation), once:
 * the escalation clears the step's deadline, so a timer job that runs again finds nothing to do. The escalation was
 * resolved when the task was created and travels in the timer job's payload.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class UserTaskOverdue
{
    /**
     * @var ActorSteps
     */
    private $steps;

    /**
     * @var WorkflowRecords
     */
    private $records;

    /**
     * @param ActorSteps      $steps
     * @param WorkflowRecords $records
     */
    public function __construct(ActorSteps $steps, WorkflowRecords $records)
    {
        $this->steps = $steps;
        $this->records = $records;
    }

    /**
     * @param  string $stepId
     * @param  array  $escalation action, actingUserId and userId (reassign) or userIds (notify).
     * @return bool Whether this call escalated the task.
     */
    public function escalate($stepId, array $escalation)
    {
        $step = $this->steps->find($stepId);
        if (
            $step === null || $step['kind'] !== UserTaskActor::KIND || $step['status'] !== ActorStepStatus::PENDING
            || empty($step['finishBy'])
        ) {
            return false;
        }
        $action = isset($escalation['action']) ? $escalation['action'] : null;
        $actingUserId = isset($escalation['actingUserId']) ? (string) $escalation['actingUserId'] : '';
        $target = $action === UserTaskEscalation::REASSIGN
            ? (isset($escalation['userId']) ? [$escalation['userId']] : [])
            : (isset($escalation['userIds']) ? (array) $escalation['userIds'] : []);
        if ($actingUserId === '' || $target === [] || in_array('', array_map('strval', $target), true)) {
            throw new NonRetryableJobError('The user task escalation payload is incomplete.');
        }
        if ($action === UserTaskEscalation::REASSIGN) {
            $userIds = [(string) $escalation['userId']];
            $set = ['actorUserId' => $userIds[0], 'assigneeRole' => null, 'finishBy' => null];
            $text = "The task \"" . self::escape((string) $step['prompt']) . "\" was not completed by {$step['finishBy']} UTC and is now assigned to ";
        } elseif ($action === UserTaskEscalation::NOTIFY) {
            $userIds = array_map('strval', (array) $escalation['userIds']);
            $set = ['finishBy' => null];
            $text = "The task \"" . self::escape((string) $step['prompt']) . "\" was not completed by {$step['finishBy']} UTC: ";
        } else {
            return false;
        }

        // One transaction: if the notice cannot be posted the step change rolls back and the job retries.
        return $this->steps->settle($stepId, [ActorStepStatus::PENDING], $set, function () use ($step, $text, $userIds, $actingUserId) {
            $this->announce($step, $text . $this->mentions($userIds), $actingUserId);
        });
    }

    /**
     * @param  string $text
     * @return string The text with Markdown link characters escaped, so it cannot add mention links.
     */
    private static function escape($text)
    {
        return preg_replace('/([\\\\\\[\\]()`*_<>])/', '\\\\$1', $text);
    }

    /**
     * @param  string[] $userIds
     * @return string Markdown links the mention recorder reads, so the users are told.
     */
    private function mentions(array $userIds)
    {
        $links = [];
        foreach ($userIds as $userId) {
            $user = $this->records->find('User', $userId);
            if ($user === null) {
                throw new NonRetryableJobError("The user {$userId} to notify no longer exists.");
            }
            $links[] = '[' . self::escape((string) $user->readAttribute('name')) . "](/app/user/{$userId})";
        }

        return implode(', ', $links) . '.';
    }

    /**
     * Posts the notice as a comment on the task's record, as the workflow's acting user.
     *
     * @param  array  $step
     * @param  string $text
     * @param  string $actingUserId
     * @return void
     */
    private function announce(array $step, $text, $actingUserId)
    {
        $relatedTo = (string) $step['entityType'];
        $relatedId = (string) $step['entityId'];
        if ($relatedTo === 'comment') {
            $comment = $this->records->find('Comment', $relatedId);
            if ($comment === null) {
                throw new NonRetryableJobError('The comment the user task belongs to no longer exists.');
            }
            $relatedTo = (string) $comment->readAttribute('relatedTo');
            $relatedId = (string) $comment->readAttribute('relatedId');
        }
        $this->records->create('Comment', [
            'comment' => $text,
            'relatedTo' => $relatedTo,
            'relatedId' => $relatedId,
        ], $actingUserId);
    }
}
