<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The `create_issue` action: creates an issue in the project `projectId`
 * names, else in the run's project (Workflows D-022). A named project must be
 * in the workflow's workspace. The issue belongs to the project member
 * `ownerId` names (or the workflow's acting user) and is assigned to
 * `assigneeId`, or else to its owner. Its type is `typeId`, else the type of
 * the issue the event is about, else the project's default type; it must be
 * a type of the project. Its `status` (id or name) is optional, else the
 * project's first status; its `priority` is optional, else medium. The
 * priority, status and type are checked by IssueLookupRules when the issue
 * is saved, so a value it refuses fails the step with its message and creates
 * nothing (Workflows D-024). A subject or description that resolves to an
 * array or object fails the step. A mapped `typeId`, `priority`, `status` or
 * `assigneeId` that resolves to null or empty counts as unset (Workflows D-023).
 *
 * In an integration flow's run about a remote record (its `remote` input),
 * the issue is linked to that record in the step's transaction; a remote
 * record already linked creates nothing and fails the step (Integrations
 * D-027, RunRemoteRecordLinks).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CreateIssueAction extends InternalWriteAction
{
    /**
     * @var RunRemoteRecordLinks|null
     */
    private $remoteLinks;

    /**
     * {@inheritdoc}
     *
     * @throws RemoteRecordLinked When the run's remote record is already linked.
     */
    public function run(array $config, RunContext $context)
    {
        $links = $this->remoteLinks();
        $remote = $links->remote($context);
        if ($remote === null) {
            return parent::run($config, $context);
        }
        $links->refuseLinked($remote);
        $outputs = parent::run($config, $context);
        $links->link($remote, $outputs['entityType'], $outputs['entityId']);

        return $outputs + ['remote' => ['type' => $remote['type'], 'id' => $remote['id']]];
    }

    /**
     * @return RunRemoteRecordLinks
     */
    private function remoteLinks()
    {
        if ($this->remoteLinks === null) {
            $this->remoteLinks = new RunRemoteRecordLinks();
        }

        return $this->remoteLinks;
    }

    /**
     * {@inheritdoc}
     */
    protected function plan(array $config, RunContext $context)
    {
        $targets = new CreateIssueTargets($this->records);
        $projectId = $this->projectId($config, $context, $targets);
        $project = $this->records->project($projectId);
        if ($project === null) {
            throw new WorkflowStepException('The run has no project to create the issue in.');
        }

        $ownerId = $this->user($config, 'ownerId', $context, true, $projectId);
        $assigneeId = $this->assigneeId($config, $context, $projectId, $ownerId);
        $typeId = $this->typeId($config, $context, $projectId, $targets);
        $values = [
            'subject' => $this->plainText($this->setting($config, 'subject', $context), 'subject'),
            'description' => $this->plainText($this->setting($config, 'description', $context, ''), 'description', true),
            'typeId' => $typeId,
            'projectId' => $projectId,
            'projectShortcode' => $project['shortCode'],
            'owner' => $ownerId,
            'reportedUser' => $ownerId,
            'assignee' => $assigneeId,
        ];
        // Priority and status are left to IssueLookupRules: a value it refuses fails the save with its message, an
        // unset one gets the default priority and the project's first status.
        $priority = $this->setting($config, 'priority', $context);
        if (!$this->isEmpty($priority)) {
            $values['priority'] = is_scalar($priority) ? trim((string) $priority) : $priority;
        }
        $status = $this->status($config, $context, $projectId);
        if ($status !== null) {
            $values = array_merge($values, $status);
        }

        return $this->createPlan('Issue', $values, $ownerId);
    }

    /**
     * @param  mixed $value A resolved setting.
     * @return bool Whether it is null or blank: a value map that matched nothing.
     */
    private function isEmpty($value)
    {
        return $value === null || (is_scalar($value) && trim((string) $value) === '');
    }

    /**
     * The assignee: `assigneeId` when it resolves to a project member, else the owner (also when a mapped
     * setting matched nothing).
     *
     * @param  array      $config
     * @param  RunContext $context
     * @param  string     $projectId
     * @param  string     $ownerId
     * @return string
     * @throws WorkflowStepException
     */
    private function assigneeId(array $config, RunContext $context, $projectId, $ownerId)
    {
        $named = $this->setting($config, 'assigneeId', $context);
        if ($this->isEmpty($named)) {
            return $ownerId;
        }
        // The selector resolves the configured setting itself; never feed it the resolved value, which is remote data.
        return $this->user($config, 'assigneeId', $context, false, $projectId);
    }

    /**
     * The status fields `status` sets: the status it names (by id or name) in the project; a name the project has
     * no status of goes as the status id, for IssueLookupRules to refuse with its message. Null when unset or
     * resolved to nothing, so the issue gets the project's first status.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @param  string     $projectId
     * @return array|null {statusId, status}, or {statusId} for an unknown one
     */
    private function status(array $config, RunContext $context, $projectId)
    {
        $named = $this->setting($config, 'status', $context);
        if ($this->isEmpty($named)) {
            return null;
        }
        if (!is_scalar($named)) {
            throw new WorkflowStepException('config.status names no issue status.');
        }
        $named = trim((string) $named);
        $row = $this->records->issueStatus($projectId, $named);

        return $row === null ? ['statusId' => $named] : ['statusId' => $row['id'], 'status' => $row['name']];
    }

    /**
     * @param  mixed  $value A resolved setting.
     * @param  string $field
     * @param  bool   $mayBeEmpty
     * @return string
     * @throws WorkflowStepException When it is an array or object (such as a Jira ADF document).
     */
    private function plainText($value, $field, $mayBeEmpty = false)
    {
        if ($value !== null && !is_scalar($value)) {
            throw new WorkflowStepException("The issue {$field} must be text, not structured data.");
        }

        return $mayBeEmpty ? (string) $value : self::text($value, $field);
    }

    /**
     * The project to create the issue in: the one `projectId` names, which must be in the workflow's workspace,
     * else the run's.
     *
     * @param  array              $config
     * @param  RunContext         $context
     * @param  CreateIssueTargets $targets
     * @return string
     * @throws WorkflowStepException
     */
    private function projectId(array $config, RunContext $context, CreateIssueTargets $targets)
    {
        $named = $this->setting($config, 'projectId', $context);
        // A step that names a project never falls back to the run's, even when its expression gives nothing.
        $configured = isset($config['projectId']) && $config['projectId'] !== '';
        if ($named === null && !$configured) {
            if ($context->projectId() === null) {
                throw new WorkflowStepException('The run has no project to create the issue in.');
            }

            return $context->projectId();
        }
        if (!is_scalar($named) || trim((string) $named) === '') {
            throw new WorkflowStepException('config.projectId names no project.');
        }
        $projectId = trim((string) $named);
        $error = $targets->projectError($projectId, $context->workflow['workspaceId'] ?? null);
        if ($error !== null) {
            throw new WorkflowStepException($error);
        }

        return $projectId;
    }

    /**
     * The issue's type: `typeId`, which must be a type of the project, else the type of the issue the event is
     * about when it is one, else the project's default type.
     *
     * @param  array              $config
     * @param  RunContext         $context
     * @param  string             $projectId
     * @param  CreateIssueTargets $targets
     * @return string
     * @throws WorkflowStepException When none is found, or the type is not one of the project's.
     */
    private function typeId(array $config, RunContext $context, $projectId, CreateIssueTargets $targets)
    {
        $typeId = $this->setting($config, 'typeId', $context);
        if (!$this->isEmpty($typeId)) {
            if (!is_scalar($typeId)) {
                throw new WorkflowStepException('config.typeId names no issue type.');
            }
            $error = $targets->typeError(trim((string) $typeId), $projectId);
            if ($error !== null) {
                throw new WorkflowStepException($error);
            }

            return trim((string) $typeId);
        }
        // The event's issue may be of another project's own type when the step names another project.
        $typeId = $this->subjectTypeId($context);
        if ($typeId === null || $typeId === '' || $targets->typeError($typeId, $projectId) !== null) {
            $typeId = $this->records->defaultIssueTypeId($projectId);
        }
        if ($typeId === null || $typeId === '') {
            throw new WorkflowStepException(
                'config.typeId is required when the event is not about an issue and the project has no default type.'
            );
        }

        return $typeId;
    }

    /**
     * The type of the issue the event is about, if it is about one.
     *
     * @param  RunContext $context
     * @return string|null
     */
    private function subjectTypeId(RunContext $context)
    {
        $subject = $context->subject();
        if ($subject === null || $subject[0] !== 'Issue') {
            return null;
        }
        $issue = $this->records->find('Issue', $subject[1]);

        return $issue ? (string) $issue->readAttribute('typeId') : null;
    }
}
