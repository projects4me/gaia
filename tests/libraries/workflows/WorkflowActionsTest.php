<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\InternalWriteAction;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\ProjectMembers;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\SideEffectClass;
use Gaia\Libraries\Workflows\UserSelector;
use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the workflow actions: what each writes, as which user,
 * and what it refuses.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Workflows
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowActionsTest extends TestCase
{
    /**
     * @var object The fake record store; `writes` lists [create|update, model, values, user].
     */
    private $records;

    /**
     * @var ActionCatalog
     */
    private $actions;

    protected function setUp(): void
    {
        $this->records = $this->records();
        $users = new UserSelector(new class extends ProjectMembers {
            public function isMember($projectId, $userId)
            {
                return ($projectId === 'project-1' && in_array($userId, ['user-owner', 'user-ada', 'user-dev'], true))
                    || ($projectId === 'project-2' && in_array($userId, ['user-service', 'user-ada'], true));
            }

            public function firstWithRole($projectId, $role)
            {
                return $role === 'Developer' ? 'user-dev' : null;
            }

            public function sponsorOf($userId)
            {
                return null;
            }
        });
        $this->actions = new ActionCatalog($this->records, $users, new ExpressionResolver($users->functions()));
    }

    public function testAssignAssignsTheIssueAsTheActingUser()
    {
        $context = $this->context('issue', 'issue-1');

        $outputs = $this->actions->action('assign')->run(['assigneeId' => '{role:Developer}'], $context);

        $this->assertSame(['update', 'Issue', ['assignee' => 'user-dev'], 'user-owner'], $this->records->writes[0]);
        $this->assertSame(['entityType' => 'Issue', 'entityId' => 'issue-1', 'changed' => ['assignee' => 'user-dev']], $outputs);
        $this->assertSame('update', $context->takeChanges()[0][1]);
    }

    public function testAssignRefusesSomeoneOutsideTheProject()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('not a member of the project');

        $this->actions->action('assign')->run(['assigneeId' => 'user-stranger'], $this->context('issue', 'issue-1'));
    }

    public function testSetFieldSetsAFieldButNotAProtectedOrUnknownOne()
    {
        $this->actions->action('set_field')->run(['field' => 'priority', 'value' => 'high'], $this->context('issue', 'issue-1'));
        $this->assertSame(['update', 'Issue', ['priority' => 'high'], 'user-owner'], $this->records->writes[0]);

        foreach (['projectId' => 'cannot set Issue.projectId', 'assignee' => 'cannot set Issue.assignee', 'status' => 'cannot set Issue.status', 'statusId' => 'cannot set Issue.statusId', 'nope' => 'has no field nope'] as $field => $message) {
            try {
                $this->actions->action('set_field')->run(['field' => $field, 'value' => 'x'], $this->context('issue', 'issue-1'));
                $this->fail("{$field} was set");
            } catch (WorkflowStepException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->actions->action('set_field')->run(['field' => 'status', 'value' => 'draft'], $this->context('wiki', 'wiki-1'));
        $this->assertSame(['update', 'Wiki', ['status' => 'draft'], 'user-owner'], $this->records->writes[1], 'only an issue protects status');
    }

    public function testSetFieldOnlyChangesModelsThatRaiseTriggerEvents()
    {
        $this->expectExceptionMessage('A workflow cannot change a User.');
        $this->actions->action('set_field')->run(['field' => 'subject', 'value' => 'x'], $this->context('user', 'user-1'));
    }

    public function testSetStatusUsesTheProjectsStatus()
    {
        $this->actions->action('set_status')->run(['status' => 'In Review'], $this->context('issue', 'issue-1'));
        $this->assertSame(['update', 'Issue', ['statusId' => 'status-review', 'status' => 'In Review'], 'user-owner'], $this->records->writes[0]);

        $this->expectExceptionMessage('The project has no issue status Gone.');
        $this->actions->action('set_status')->run(['status' => 'Gone'], $this->context('issue', 'issue-1'));
    }

    public function testACommentBelongsToTheChosenMember()
    {
        $this->actions->action('add_comment')->run(
            ['body' => 'Picked up {issue.subject}', 'ownerId' => 'user-ada'],
            $this->context('issue', 'issue-1')
        );
        $this->actions->action('add_comment')->run(['body' => 'Thanks'], $this->context('comment', 'comment-1'));

        $this->assertSame(
            ['create', 'Comment', ['comment' => 'Picked up Ship it', 'relatedTo' => 'issue', 'relatedId' => 'issue-1'], 'user-ada'],
            $this->records->writes[0]
        );
        $this->assertSame(
            ['create', 'Comment', ['comment' => 'Thanks', 'relatedTo' => 'issue', 'relatedId' => 'issue-9'], 'user-owner'],
            $this->records->writes[1],
            'a comment on a comment goes on the commented record'
        );
    }

    public function testACreatedIssueBelongsToAndIsAssignedToTheChosenMember()
    {
        $context = $this->context('issue', 'issue-1');

        $outputs = $this->actions->action('create_issue')->run(['subject' => 'Follow up {issue.subject}', 'ownerId' => 'user-ada'], $context);

        $this->assertSame(['create', 'Issue', [
            'subject' => 'Follow up Ship it',
            'description' => '',
            'typeId' => 'type-task',
            'projectId' => 'project-1',
            'projectShortcode' => 'agaia',
            'owner' => 'user-ada',
            'reportedUser' => 'user-ada',
            'assignee' => 'user-ada',
        ], 'user-ada'], $this->records->writes[0]);
        $this->assertSame('user-ada', $outputs['createdUser']);
        $this->assertSame('create', $context->takeChanges()[0][1]);

        $this->actions->action('create_issue')->run(
            ['subject' => 'Review', 'typeId' => 'type-bug', 'assigneeId' => '{role:Developer}'],
            $context
        );
        $this->assertSame(
            ['type-bug', 'user-owner', 'user-dev'],
            [$this->records->writes[1][2]['typeId'], $this->records->writes[1][2]['owner'], $this->records->writes[1][2]['assignee']]
        );
    }

    public function testACreatedIssueTakesAStatusAndEmptyMappedSettingsUseTheDefaults()
    {
        $context = $this->context('issue', 'issue-1');
        $action = $this->actions->action('create_issue');

        $action->run(['subject' => 'A', 'status' => 'In Review'], $context);
        $this->assertSame(['status-review', 'In Review'], [$this->records->writes[0][2]['statusId'], $this->records->writes[0][2]['status']]);

        $action->run(['subject' => 'B', 'status' => '{event.missing}', 'priority' => '{event.missing}', 'typeId' => '{event.missing}', 'assigneeId' => '{event.missing}'], $context);
        $values = $this->records->writes[1][2];
        $this->assertArrayNotHasKey('statusId', $values);
        $this->assertArrayNotHasKey('priority', $values);
        $this->assertSame(['type-task', $values['owner']], [$values['typeId'], $values['assignee']]);
    }

    public function testACreatedIssueWithAnUnknownStatusLeavesTheRefusalToTheLookupRules()
    {
        $this->actions->action('create_issue')->run(['subject' => 'A', 'status' => 'Nope'], $this->context('issue', 'issue-1'));
        $this->assertSame('Nope', $this->records->writes[0][2]['statusId']);
        $this->assertArrayNotHasKey('status', $this->records->writes[0][2]);
    }

    public function testACreatedIssuePassesItsPriorityAsResolved()
    {
        $this->actions->action('create_issue')->run(['subject' => 'A', 'priority' => 'Urgent'], $this->context('issue', 'issue-1'));
        $this->assertSame('Urgent', $this->records->writes[0][2]['priority']);
    }

    public function testACreatedIssueWithStructuredTextFailsTheStep()
    {
        $context = $this->context('issue', 'issue-1');
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('The issue description must be text, not structured data.');
        $this->actions->action('create_issue')->run(['subject' => 'A', 'description' => '{issue}'], $context);
    }

    public function testTheActingUserMustBeAProjectMemberToOwnACreatedRecord()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('config.ownerId names user user-stranger, who is not a member of the project.');

        $context = new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Triage', 'version' => 1], 'user-stranger', [
            'projectId' => 'project-1',
            'resource' => ['type' => 'issue', 'id' => 'issue-1'],
        ]);
        $this->actions->action('add_comment')->run(['body' => 'x'], $context);
    }

    public function testCreatingAnIssueOutsideAnIssueEventNeedsAType()
    {
        $this->expectExceptionMessage('config.typeId is required');

        $this->actions->action('create_issue')->run(['subject' => 'Weekly review'], $this->context(null, null));
    }

    public function testAWebhookRunCreatesTheIssueInTheProjectTheStepNames()
    {
        $context = $this->webhookContext();

        $outputs = $this->actions->action('create_issue')->run(
            ['subject' => 'Jira {event.key}', 'projectId' => 'project-2', 'assigneeId' => 'user-ada'],
            $context
        );

        $this->assertSame(['create', 'Issue', [
            'subject' => 'Jira JRA-7',
            'description' => '',
            'typeId' => 'type-task-2',
            'projectId' => 'project-2',
            'projectShortcode' => 'jira',
            'owner' => 'user-service',
            'reportedUser' => 'user-service',
            'assignee' => 'user-ada',
        ], 'user-service'], $this->records->writes[0], 'the service user owns it; the project default type is used');
        $this->assertSame('user-service', $outputs['createdUser']);
    }

    public function testAWebhookRunWithoutAProjectStillFailsClearly()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('The run has no project to create the issue in.');

        $this->actions->action('create_issue')->run(['subject' => 'Jira'], $this->webhookContext());
    }

    public function testANamedProjectThatResolvesToNothingDoesNotFallBackToTheRunsProject()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('config.projectId names no project.');

        $this->actions->action('create_issue')->run(['subject' => 'Jira', 'projectId' => '{event.missing}'], $this->webhookContext());
    }

    public function testTheDefaultIssueTypeNameIsDefinedOnTheRecords()
    {
        $constant = new \ReflectionClassConstant(WorkflowRecords::class, 'DEFAULT_ISSUE_TYPE');

        $this->assertSame('Task', $constant->getValue());
    }

    public function testTheNamedProjectMustBeInTheWorkflowsWorkspace()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage("config.projectId names project project-far, which is not in the workflow's workspace.");

        $this->actions->action('create_issue')->run(['subject' => 'Jira', 'projectId' => '{event.project}'], $this->webhookContext(['project' => 'project-far']));
    }

    public function testTheOwnerMustBeAMemberOfTheNamedProject()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('config.ownerId names user user-owner, who is not a member of the project.');

        // user-owner is a member of the run's project-1, not of project-2.
        $this->actions->action('create_issue')->run(['subject' => 'Follow up', 'projectId' => 'project-2'], $this->context('issue', 'issue-1'));
    }

    public function testATypeOfAnotherProjectIsRefusedWhenTheStepRuns()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('config.typeId names issue type type-bug, which is not a type of project project-2.');

        $this->actions->action('create_issue')->run(
            ['subject' => 'Jira', 'projectId' => 'project-2', 'typeId' => 'type-bug'],
            $this->webhookContext()
        );
    }

    public function testASharedTypeCanBeUsedInAnyProject()
    {
        $this->actions->action('create_issue')->run(
            ['subject' => 'Jira', 'projectId' => 'project-2', 'typeId' => 'type-shared'],
            $this->webhookContext()
        );

        $this->assertSame('type-shared', $this->records->writes[0][2]['typeId']);
    }

    public function testTheEventIssuesTypeGivesWayToTheDefaultInAnotherProject()
    {
        $context = new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Triage', 'version' => 1], 'user-ada', [
            'projectId' => 'project-1',
            'resource' => ['type' => 'issue', 'id' => 'issue-1'],
        ]);

        $this->actions->action('create_issue')->run(['subject' => 'Mirror', 'projectId' => 'project-2'], $context);

        $this->assertSame(['project-2', 'type-task-2'], [$this->records->writes[0][2]['projectId'], $this->records->writes[0][2]['typeId']]);
    }

    public function testACreatedWikiPageBelongsToTheChosenMember()
    {
        $this->actions->action('create_wiki')->run(['title' => 'Notes {issue.subject}', 'ownerId' => '{role:Developer}'], $this->context('issue', 'issue-1'));

        $this->assertSame(['create', 'Wiki', [
            'name' => 'Notes Ship it',
            'markUp' => '',
            'projectId' => 'project-1',
            'status' => 'published',
            'locked' => 0,
            'upvotes' => 0,
        ], 'user-dev'], $this->records->writes[0]);
    }

    public function testAssignPreviewsTheChangeAndWritesNothing()
    {
        $preview = $this->actions->action('assign')->preview(['assigneeId' => '{role:Developer}'], $this->context('issue', 'issue-1'));

        $this->assertSame(['model' => 'Issue', 'id' => 'issue-1', 'fields' => ['assignee' => ['before' => 'user-old', 'after' => 'user-dev']]], $preview);
        $this->assertSame([], $this->records->writes);
        $this->expectExceptionMessage('not a member of the project');
        $this->actions->action('assign')->preview(['assigneeId' => 'user-stranger'], $this->context('issue', 'issue-1'));
    }

    public function testSetFieldPreviewShowsBeforeAndAfterAndFailsLikeRun()
    {
        $preview = $this->actions->action('set_field')->preview(['field' => 'priority', 'value' => 'high'], $this->context('issue', 'issue-1'));
        $this->assertSame(['priority' => ['before' => 'low', 'after' => 'high']], $preview['fields']);
        $this->assertSame([], $this->records->writes);

        foreach (['projectId' => 'cannot set Issue.projectId', 'status' => 'cannot set Issue.status', 'nope' => 'has no field nope'] as $field => $message) {
            try {
                $this->actions->action('set_field')->preview(['field' => $field, 'value' => 'x'], $this->context('issue', 'issue-1'));
                $this->fail("{$field} previewed");
            } catch (WorkflowStepException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testSetFieldPreviewMasksSecureFields()
    {
        $preview = $this->actions->action('set_field')->preview(['field' => 'password', 'value' => 'hunter2'], $this->context('issue', 'issue-1'));

        $this->assertSame(['password' => ['before' => InternalWriteAction::MASK, 'after' => InternalWriteAction::MASK]], $preview['fields']);
    }

    public function testSetStatusPreviewsTheStatusAndFailsLikeRun()
    {
        $preview = $this->actions->action('set_status')->preview(['status' => 'In Review'], $this->context('issue', 'issue-1'));
        $this->assertSame(
            ['statusId' => ['before' => null, 'after' => 'status-review'], 'status' => ['before' => 'Open', 'after' => 'In Review']],
            $preview['fields']
        );
        $this->assertSame([], $this->records->writes);

        $this->expectExceptionMessage('The project has no issue status Gone.');
        $this->actions->action('set_status')->preview(['status' => 'Gone'], $this->context('issue', 'issue-1'));
    }

    public function testAddCommentPreviewsANewComment()
    {
        $preview = $this->actions->action('add_comment')->preview(['body' => 'Hi {issue.subject}'], $this->context('issue', 'issue-1'));

        $this->assertSame('Comment', $preview['model']);
        $this->assertSame('new', $preview['id']);
        $this->assertSame(['before' => null, 'after' => 'Hi Ship it'], $preview['fields']['comment']);
        $this->assertSame([], $this->records->writes);

        $this->expectExceptionMessage('config.body resolves to nothing.');
        $this->actions->action('add_comment')->preview([], $this->context('issue', 'issue-1'));
    }

    public function testCreateIssuePreviewsANewIssueAndFailsLikeRun()
    {
        $preview = $this->actions->action('create_issue')->preview(['subject' => 'Follow up'], $this->context('issue', 'issue-1'));

        $this->assertSame(['Issue', 'new'], [$preview['model'], $preview['id']]);
        $this->assertSame(['before' => null, 'after' => 'type-task'], $preview['fields']['typeId']);
        $this->assertSame([], $this->records->writes);

        $this->expectExceptionMessage('config.typeId is required');
        $this->actions->action('create_issue')->preview(['subject' => 'Weekly'], $this->context(null, null));
    }

    public function testCreateWikiPreviewsANewPageAndFailsLikeRun()
    {
        $preview = $this->actions->action('create_wiki')->preview(['title' => 'Notes'], $this->context('issue', 'issue-1'));

        $this->assertSame(['Wiki', 'new'], [$preview['model'], $preview['id']]);
        $this->assertSame(['before' => null, 'after' => 'Notes'], $preview['fields']['name']);
        $this->assertSame([], $this->records->writes);

        $this->expectExceptionMessage('config.title resolves to nothing.');
        $this->actions->action('create_wiki')->preview([], $this->context('issue', 'issue-1'));
    }

    public function testEveryInternalWriteActionInTheCatalogIsAPreviewableAction()
    {
        $kinds = (new \ReflectionClassConstant(ActionCatalog::class, 'ACTIONS'))->getValue();
        $this->assertNotEmpty($kinds);
        $nodes = new NodeKindCatalog();
        foreach (array_keys($kinds) as $kind) {
            if ($nodes->sideEffectOf($kind) !== SideEffectClass::INTERNAL_WRITE) {
                continue;
            }
            $action = $this->actions->action($kind);
            $this->assertInstanceOf(InternalWriteAction::class, $action, "{$kind} previews");
        }
    }

    public function testNotifyAndCallToolCannotRunYet()
    {
        foreach (['notify', 'call_tool'] as $kind) {
            try {
                $this->actions->action($kind);
                $this->fail("{$kind} ran");
            } catch (WorkflowStepException $e) {
                $this->assertSame("Action {$kind} cannot run yet.", $e->getMessage());
            }
        }
    }

    public function testAnActionOnARecordThatIsGoneFails()
    {
        $this->expectExceptionMessage('Issue issue-gone no longer exists.');

        $this->actions->action('assign')->run(['assigneeId' => 'user-ada'], $this->context('issue', 'issue-gone'));
    }

    /**
     * @param  string|null $type
     * @param  string|null $id
     * @return RunContext
     */
    private function context($type, $id)
    {
        $payload = ['projectId' => 'project-1', 'issue' => ['subject' => 'Ship it']];
        if ($type !== null) {
            $payload['resource'] = ['type' => $type, 'id' => $id];
        }

        return new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Triage', 'version' => 1], 'user-owner', $payload);
    }

    /**
     * The context of a run an inbound webhook started: no project, acting as the connection's service user, in a
     * flow of workspace ws-1.
     *
     * @param  array $event
     * @return RunContext
     */
    private function webhookContext(array $event = [])
    {
        return new RunContext(
            'run-1',
            ['id' => 'wf-1', 'name' => 'Jira in', 'version' => 1, 'kind' => 'integration_flow', 'workspaceId' => 'ws-1'],
            'user-service',
            ['eventName' => 'inbound_webhook', 'event' => $event + ['key' => 'JRA-7'], 'linked' => null]
        );
    }

    /**
     * A record store with issue-1 (a task in project-1) and comment-1 (on issue-9).
     *
     * @return WorkflowRecords
     */
    private function records()
    {
        return new class extends WorkflowRecords {
            public $writes = [];

            public function find($model, $id)
            {
                $rows = [
                    'Issue' => ['issue-1' => ['id' => 'issue-1', 'projectId' => 'project-1', 'typeId' => 'type-task', 'assignee' => 'user-old', 'priority' => 'low', 'status' => 'Open', 'password' => 'old']],
                    'Comment' => ['comment-1' => ['id' => 'comment-1', 'relatedTo' => 'issue', 'relatedId' => 'issue-9']],
                    'Wiki' => ['wiki-1' => ['id' => 'wiki-1', 'projectId' => 'project-1']],
                    'User' => ['user-1' => ['id' => 'user-1']],
                ];

                return isset($rows[$model][$id]) ? $this->record($model, $rows[$model][$id]) : null;
            }

            public function create($model, array $values, $userId)
            {
                $this->writes[] = ['create', $model, $values, $userId];
                return $this->record($model, ['id' => strtolower($model) . '-new'] + $values);
            }

            public function update($record, array $values, $userId)
            {
                $this->writes[] = ['update', $record->model, $values, $userId];
                return $record;
            }

            public function modelName($record)
            {
                return $record->model;
            }

            public function fields($model)
            {
                return ['assignee' => 'string', 'password' => 'string', 'priority' => 'string', 'projectId' => 'string', 'status' => 'string', 'subject' => 'string'];
            }

            public function issueStatus($projectId, $status)
            {
                return $projectId === 'project-1' && $status === 'In Review' ? ['id' => 'status-review', 'name' => 'In Review'] : null;
            }

            public function project($projectId)
            {
                $projects = [
                    'project-1' => ['shortCode' => 'agaia', 'workspaceId' => 'ws-1'],
                    'project-2' => ['shortCode' => 'jira', 'workspaceId' => 'ws-1'],
                    'project-far' => ['shortCode' => 'far', 'workspaceId' => 'ws-2'],
                ];

                return $projects[$projectId] ?? null;
            }

            public function issueTypeInProject($typeId, $projectId)
            {
                $types = ['type-task' => 'project-1', 'type-bug' => 'project-1', 'type-task-2' => 'project-2', 'type-shared' => null];

                return array_key_exists($typeId, $types) && ($types[$typeId] === null || $types[$typeId] === $projectId);
            }

            public function defaultIssueTypeId($projectId)
            {
                return $projectId === 'project-2' ? 'type-task-2' : null;
            }

            private function record($model, array $values)
            {
                return new class ($model, $values) {
                    public $model;
                    private $values;

                    public function __construct($model, array $values)
                    {
                        $this->model = $model;
                        $this->values = $values;
                    }

                    public function readAttribute($field)
                    {
                        return isset($this->values[$field]) ? $this->values[$field] : null;
                    }
                };
            }
        };
    }
}
