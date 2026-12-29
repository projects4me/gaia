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
 * a type of the project.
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
    public const DEFAULT_PRIORITY = 'medium';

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
        $assigneeId = isset($config['assigneeId']) && $config['assigneeId'] !== ''
            ? $this->user($config, 'assigneeId', $context, false, $projectId)
            : $ownerId;
        $typeId = $this->typeId($config, $context, $projectId, $targets);

        return $this->createPlan('Issue', [
            'subject' => self::text($this->setting($config, 'subject', $context), 'subject'),
            'description' => (string) $this->setting($config, 'description', $context, ''),
            'typeId' => $typeId,
            'priority' => (string) $this->setting($config, 'priority', $context, self::DEFAULT_PRIORITY),
            'projectId' => $projectId,
            'projectShortcode' => $project['shortCode'],
            'owner' => $ownerId,
            'reportedUser' => $ownerId,
            'assignee' => $assigneeId,
        ], $ownerId);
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
        if ($typeId !== null) {
            if (!is_scalar($typeId) || trim((string) $typeId) === '') {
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
