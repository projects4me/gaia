<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The `user_task` actor: asks a project member to fill in fields of the
 * record the event is about. `assignee` names a user, an expression naming
 * one, or a role (`{role:Reviewer}`: its longest-standing member in the
 * project is the assignee, and any member holding the role may complete
 * it). `fields` lists the record's fields the form asks for, each required
 * or not. The task is announced with its title as a comment on the record,
 * as the workflow's acting user, and recorded as a pending step; the run
 * waits until the task is completed (UserTaskCompletion) and goes on by
 * `done`.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class UserTaskActor extends WorkflowAction
{
    public const KIND = 'user_task';

    /**
     * The port taken when the task is completed.
     */
    public const DONE = 'done';

    /**
     * @var ActorSteps
     */
    private $steps;

    /**
     * @param WorkflowRecords    $records
     * @param UserSelector       $users
     * @param ExpressionResolver $expressions
     * @param ActorSteps         $steps
     */
    public function __construct(
        WorkflowRecords $records,
        UserSelector $users,
        ExpressionResolver $expressions,
        ActorSteps $steps
    ) {
        parent::__construct($records, $users, $expressions);
        $this->steps = $steps;
    }

    /**
     * {@inheritdoc}
     */
    public function run(array $config, RunContext $context)
    {
        $record = $this->subject($context);
        $subject = $this->describe($record);
        $form = $this->form($config, $subject['entityType']);
        $title = self::text($this->setting($config, 'title', $context), 'title');
        $roleId = $this->users->selectRole('assignee', isset($config['assignee']) ? $config['assignee'] : null);
        $userId = $this->user($config, 'assignee', $context);

        list($relatedTo, $relatedId) = $this->commentTarget($record);
        $comment = $this->createRecord('Comment', [
            'comment' => $title,
            'relatedTo' => $relatedTo,
            'relatedId' => $relatedId,
        ], $context->actingUserId, $context);

        $step = [
            'id' => $context->step['id'],
            'runId' => $context->runId,
            'workflowId' => (string) $context->workflow['id'],
            'nodeId' => $context->step['nodeId'],
            'kind' => self::KIND,
            'actorUserId' => $userId,
            'projectId' => $context->projectId(),
            'entityType' => strtolower($subject['entityType']),
            'entityId' => $subject['entityId'],
            'prompt' => $title,
            'form' => $form->toJson(),
        ];
        if ($roleId !== null) {
            $step['assigneeRole'] = $roleId;
        }
        $this->steps->create($step);

        $outputs = ['userId' => $userId, 'noticeId' => $comment['entityId']];

        return $roleId === null ? $outputs : $outputs + ['assigneeRole' => $roleId];
    }

    /**
     * The form the config asks for on a record of the model.
     *
     * @param  array  $config
     * @param  string $model
     * @return UserTaskForm
     * @throws WorkflowStepException
     */
    private function form(array $config, $model)
    {
        if (!in_array($model, (new TriggerEventCatalog())->models(), true)) {
            throw new WorkflowStepException("A user task cannot fill in a {$model}.");
        }
        $forbidden = $model === 'Issue'
            ? array_merge(SetFieldAction::PROTECTED_FIELDS, SetFieldAction::ISSUE_STATUS_FIELDS)
            : SetFieldAction::PROTECTED_FIELDS;

        return UserTaskForm::fromConfig(
            isset($config['fields']) ? $config['fields'] : null,
            $model,
            $this->records->fields($model),
            array_merge($forbidden, $this->records->secureFields($model))
        );
    }
}
