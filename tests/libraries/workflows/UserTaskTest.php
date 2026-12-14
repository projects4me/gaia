<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\AclRecordWriteGuard;
use Gaia\Libraries\Workflows\ActorCatalog;
use Gaia\Libraries\Workflows\ActorStepRefusal;
use Gaia\Libraries\Workflows\ActorStepReports;
use Gaia\Libraries\Workflows\ActorSteps;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\NodeConfigRules;
use Gaia\Libraries\Workflows\ProjectMembers;
use Gaia\Libraries\Workflows\RecordWriteGuard;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\UserReplies;
use Gaia\Libraries\Workflows\UserSelector;
use Gaia\Libraries\Workflows\UserTaskCompletion;
use Gaia\Libraries\Workflows\UserTaskForm;
use Gaia\Libraries\Workflows\WaitingStepResumer;
use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the 'User task' actor (UserTaskActor), its form
 * (UserTaskForm) and its completion (UserTaskCompletion through
 * ActorStepReports).
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Workflows
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class UserTaskTest extends TestCase
{
    /**
     * @var object The fake record store; `writes` lists [action, model, values, user].
     */
    private $records;

    /**
     * @var object The fake actor steps; `rows` by id.
     */
    private $steps;

    /**
     * @var ProjectMembers
     */
    private $members;

    /**
     * @var array[] The answers handed to the engine: [stepId, port, outputs].
     */
    private $resumed = [];

    /**
     * @var array|null What the fake guard refuses: [code, message], or null to allow.
     */
    private $refusal;

    /**
     * @var array[] The writes the guard was asked about: [model, id, values].
     */
    private $guarded = [];

    /**
     * @var ActorCatalog
     */
    private $actors;

    protected function setUp(): void
    {
        $this->records = $this->records();
        $this->steps = $this->steps();
        $this->members = $this->members();
        $users = new UserSelector($this->members);
        $this->actors = new ActorCatalog($this->records, $users, new ExpressionResolver($users->functions()), $this->steps);
    }

    public function testAUserTaskAssignedByRoleWaitsOnTheRolesFirstMemberAndKeepsTheRoleAndForm()
    {
        $outputs = $this->actors->actor('user_task')->run([
            'title' => 'Triage {issue.subject}',
            'assignee' => '{role:Reviewer}',
            'fields' => [['field' => 'description', 'required' => true], ['field' => 'estimate']],
        ], $this->context());

        $step = $this->steps->rows['step-1'];
        $this->assertSame(
            ['user_task', 'user-ada', 'role-reviewer', 'project-1', 'issue', 'issue-1', 'Triage Ship it', 'pending'],
            [
                $step['kind'], $step['actorUserId'], $step['assigneeRole'], $step['projectId'], $step['entityType'],
                $step['entityId'], $step['prompt'], $step['status'],
            ]
        );
        $this->assertSame(
            [['field' => 'description', 'required' => true], ['field' => 'estimate', 'required' => false]],
            json_decode($step['form'], true)
        );
        $this->assertSame(
            [['create', 'Comment', ['comment' => 'Triage Ship it', 'relatedTo' => 'issue', 'relatedId' => 'issue-1'], 'user-owner']],
            $this->records->writes
        );
        $this->assertSame(['userId' => 'user-ada', 'noticeId' => 'comment-new', 'assigneeRole' => 'role-reviewer'], $outputs);
    }

    public function testAUserTaskAssignedToAUserHasNoRole()
    {
        $outputs = $this->actors->actor('user_task')->run(
            ['title' => 'Fill in', 'assignee' => 'user-bob', 'fields' => [['field' => 'description']]],
            $this->context()
        );

        $this->assertSame('user-bob', $this->steps->rows['step-1']['actorUserId']);
        $this->assertArrayNotHasKey('assigneeRole', $this->steps->rows['step-1']);
        $this->assertArrayNotHasKey('assigneeRole', $outputs);
    }

    /**
     * @dataProvider badConfigs
     */
    public function testAUserTaskRefusesABadConfig(array $config, $message)
    {
        try {
            $this->actors->actor('user_task')->run($config + [
                'title' => 'Fill in',
                'assignee' => 'user-bob',
                'fields' => [['field' => 'description']],
            ], $this->context());
            $this->fail('The bad config was taken.');
        } catch (WorkflowStepException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $this->steps->rows);
        $this->assertSame([], $this->records->writes);
    }

    /**
     * @return array
     */
    public static function badConfigs()
    {
        return [
            'secure field' => [['fields' => [['field' => 'token']]], 'cannot ask for Issue.token'],
            'protected field' => [['fields' => [['field' => 'assignee']]], 'cannot ask for Issue.assignee'],
            'status field' => [['fields' => [['field' => 'status']]], 'cannot ask for Issue.status'],
            'unknown field' => [['fields' => [['field' => 'colour']]], 'A Issue has no field colour.'],
            'no fields' => [['fields' => []], 'config.fields must be a non-empty list'],
            'outsider' => [['assignee' => 'user-stranger'], 'not a member of the project'],
            'unknown role' => [['assignee' => '{role:Ghost}'], 'names role Ghost, which does not exist'],
            'no title' => [['title' => '{issue.missing}'], 'config.title resolves to nothing.'],
        ];
    }

    /**
     * @dataProvider formShapes
     */
    public function testTheFormsShapeIsCheckedAtPublish($fields, $error)
    {
        $errors = (new NodeConfigRules())->errors('actor', 'user_task', [
            'title' => 'Fill in',
            'assignee' => '{issue.assignee}',
            'fields' => $fields,
        ]);

        $this->assertSame($error === null ? [] : [$error], $errors);
    }

    /**
     * @return array
     */
    public static function formShapes()
    {
        return [
            'fine' => [[['field' => 'description', 'required' => true], ['field' => 'estimate']], null],
            'not a list' => [['field' => 'description'], 'config.fields must be a non-empty list of {field, required}.'],
            'other keys' => [[['field' => 'description', 'label' => 'D']], 'config.fields[0] must be {field, required}.'],
            'no field' => [[['required' => true]], 'config.fields[0].field must name a field.'],
            'bad required' => [[['field' => 'description', 'required' => 'yes']], 'config.fields[0].required must be true or false.'],
            'twice' => [[['field' => 'description'], ['field' => 'description']], 'config.fields lists description twice.'],
        ];
    }

    public function testAMemberOfTheRoleCompletesTheTaskAndTheValuesLandOnTheRecordAsThem()
    {
        $this->steps->rows['step-task'] = $this->taskStep();

        $this->reports()->update('step-task', 'user-carol', [
            'outcome' => 'done',
            'values' => ['description' => 'Repro steps', 'estimate' => 3],
        ]);

        $this->assertSame(
            [['update', 'Issue', ['description' => 'Repro steps', 'estimate' => 3], 'user-carol']],
            $this->records->writes
        );
        $this->assertSame([['Issue', 'issue-1', ['description' => 'Repro steps', 'estimate' => 3]]], $this->guarded);
        $this->assertSame(
            [['step-task', 'done', ['userId' => 'user-carol', 'values' => ['description' => 'Repro steps', 'estimate' => 3]]]],
            $this->resumed
        );
        $step = $this->steps->rows['step-task'];
        $this->assertSame(['finished', 'done', 'user-carol'], [$step['status'], $step['outcome'], $step['actorUserId']]);
    }

    public function testTheAssigneeCompletesWithOnlyTheRequiredFields()
    {
        $this->steps->rows['step-task'] = $this->taskStep();

        $this->reports()->update('step-task', 'user-ada', ['outcome' => 'done', 'status' => 'finished', 'values' => ['description' => 'Done']]);

        $this->assertSame([['update', 'Issue', ['description' => 'Done'], 'user-ada']], $this->records->writes);
        $this->assertCount(1, $this->resumed);
    }

    /**
     * @dataProvider refusedCompletions
     */
    public function testCompletionsAreRefused($userId, array $update, $code, $message)
    {
        $this->steps->rows['step-task'] = $this->taskStep();

        $this->assertRefused($code, $message, function () use ($userId, $update) {
            $this->reports()->update('step-task', $userId, $update);
        });
        $this->assertSame('pending', $this->steps->rows['step-task']['status']);
        $this->assertSame([], $this->records->writes);
        $this->assertSame([], $this->resumed);
    }

    /**
     * @return array
     */
    public static function refusedCompletions()
    {
        $done = ['outcome' => 'done', 'values' => ['description' => 'x']];

        return [
            'not the assignee' => ['user-bob', $done, 403, 'Only the task\'s assignee'],
            'role holder outside the project' => ['user-stranger', $done, 403, 'Only the task\'s assignee'],
            'missing required field' => ['user-carol', ['outcome' => 'done', 'values' => ['estimate' => 2]], 422, 'The task needs description.'],
            'blank required field' => ['user-carol', ['outcome' => 'done', 'values' => ['description' => '  ']], 422, 'The task needs description.'],
            'field not on the form' => ['user-carol', ['outcome' => 'done', 'values' => ['description' => 'x', 'subject' => 'y']], 422, 'no field subject'],
            'values not an object' => ['user-carol', ['outcome' => 'done', 'values' => ['x']], 422, 'values must be an object'],
            'nested value' => ['user-carol', ['outcome' => 'done', 'values' => ['description' => ['x']]], 422, 'values.description must be a plain value'],
            'other outcome' => ['user-carol', ['outcome' => 'failed', 'values' => ['description' => 'x']], 422, 'Send outcome: done'],
            'no outcome' => ['user-carol', ['values' => ['description' => 'x']], 422, 'Send outcome: done'],
            'other status' => ['user-carol', $done + ['status' => 'claimed'], 422, 'sets status finished'],
            'comment' => ['user-carol', $done + ['comment' => 'hi'], 422, 'not comment'],
        ];
    }

    public function testACompletionTheUserMayNotWriteIsRefused()
    {
        $this->steps->rows['step-task'] = $this->taskStep();
        $this->refusal = [403, 'You may not change Issue.description.'];

        $this->assertRefused(403, 'You may not change Issue.description.', function () {
            $this->reports()->update('step-task', 'user-carol', ['outcome' => 'done', 'values' => ['description' => 'x']]);
        });
        $this->assertSame('pending', $this->steps->rows['step-task']['status']);
        $this->assertSame([], $this->resumed);
    }

    public function testAFinishedTaskCannotBeCompletedAgain()
    {
        $this->steps->rows['step-task'] = ['status' => 'finished'] + $this->taskStep();

        $this->assertRefused(409, 'is not pending', function () {
            $this->reports()->update('step-task', 'user-ada', ['outcome' => 'done', 'values' => ['description' => 'x']]);
        });
    }

    public function testATaskAnsweredMeanwhileIsNotCompletedTwice()
    {
        $this->steps->rows['step-task'] = $this->taskStep();
        $this->steps->race = function ($steps) {
            $steps->rows['step-task']['status'] = 'finished';
        };

        $this->assertRefused(409, 'is not pending', function () {
            $this->reports()->update('step-task', 'user-ada', ['outcome' => 'done', 'values' => ['description' => 'x']]);
        });
        $this->assertSame([], $this->records->writes);
        $this->assertSame([], $this->resumed);
    }

    public function testValuesAreRefusedOnAnAgentsStep()
    {
        $this->steps->rows['step-agent'] = [
            'id' => 'step-agent', 'kind' => 'run_agent', 'actorUserId' => 'user-agent', 'status' => 'claimed',
        ];

        $this->assertRefused(422, 'Only a user task is completed with values.', function () {
            $this->reports()->update('step-agent', 'user-agent', ['outcome' => 'done', 'values' => ['description' => 'x']]);
        });
    }

    public function testTheFormRoundTripsThroughTheStep()
    {
        $form = UserTaskForm::fromConfig(
            [['field' => ' description ', 'required' => true]],
            'Issue',
            ['description' => 'string'],
            []
        );

        $this->assertSame('[{"field":"description","required":true}]', $form->toJson());
        $this->assertSame(['description' => 'x'], UserTaskForm::fromJson($form->toJson())->values(['description' => 'x']));
        $this->assertSame([], UserTaskForm::fromJson(null)->values(null));
    }

    /**
     * @return ActorStepReports
     */
    private function reports()
    {
        $resumer = $this->resumer();
        $guard = new class ($this->refusal, $this->guarded) implements RecordWriteGuard {
            private $refusal;
            private $guarded;

            public function __construct($refusal, array &$guarded)
            {
                $this->refusal = $refusal;
                $this->guarded = &$guarded;
            }

            public function assertMayUpdate($model, $id, array $values)
            {
                $this->guarded[] = [$model, $id, $values];
                if ($this->refusal !== null) {
                    throw new ActorStepRefusal($this->refusal[1], $this->refusal[0]);
                }
            }
        };

        return new ActorStepReports(
            $this->steps,
            $resumer,
            new UserTaskCompletion(new UserReplies($this->steps, $resumer), $this->records, $this->members, $guard)
        );
    }

    /**
     * @param  int      $code
     * @param  string   $message
     * @param  callable $update
     * @return void
     */
    public function testTheRecordGuardRefusesEveryWriteWithoutAnAcl()
    {
        $this->assertRefused(403, 'no access check', function () {
            (new AclRecordWriteGuard(null))->assertMayUpdate('Issue', 'issue-1', ['description' => 'x']);
        });
    }

    private function assertRefused($code, $message, callable $update)
    {
        try {
            $update();
            $this->fail("The update was not refused with {$code}.");
        } catch (ActorStepRefusal $refusal) {
            $this->assertSame($code, $refusal->getCode(), $refusal->getMessage());
            $this->assertStringContainsString($message, $refusal->getMessage());
        }
    }

    /**
     * A user task on issue-1 for the Reviewer role, first member user-ada.
     *
     * @return array
     */
    private static function taskStep()
    {
        return [
            'id' => 'step-task', 'kind' => 'user_task', 'actorUserId' => 'user-ada', 'assigneeRole' => 'role-reviewer',
            'projectId' => 'project-1', 'status' => 'pending', 'entityType' => 'issue', 'entityId' => 'issue-1',
            'form' => '[{"field":"description","required":true},{"field":"estimate","required":false}]',
        ];
    }

    /**
     * @return RunContext
     */
    private function context()
    {
        $context = new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Triage', 'version' => 1], 'user-owner', [
            'projectId' => 'project-1',
            'issue' => ['subject' => 'Ship it'],
            'resource' => ['type' => 'issue', 'id' => 'issue-1'],
        ]);
        $context->step = ['id' => 'step-1', 'nodeId' => 'node-1'];

        return $context;
    }

    /**
     * Project-1's members: user-owner, user-ada, user-bob and user-carol; user-ada (first) and user-carol hold
     * Reviewer, and so does user-stranger, who is no member.
     *
     * @return ProjectMembers
     */
    private function members()
    {
        return new class extends ProjectMembers {
            public function isMember($projectId, $userId)
            {
                return $projectId === 'project-1' && in_array($userId, ['user-owner', 'user-ada', 'user-bob', 'user-carol'], true);
            }

            public function firstWithRole($projectId, $role)
            {
                return $role === 'Reviewer' ? 'user-ada' : null;
            }

            public function roleId($role)
            {
                return in_array($role, ['Reviewer', 'role-reviewer'], true) ? 'role-reviewer' : null;
            }

            public function holdsRole($projectId, $userId, $roleId)
            {
                return $this->isMember($projectId, $userId) && $roleId === 'role-reviewer'
                    && in_array($userId, ['user-ada', 'user-carol', 'user-stranger'], true);
            }
        };
    }

    /**
     * @return WaitingStepResumer
     */
    private function resumer()
    {
        $resumed = &$this->resumed;

        return new class ($resumed) implements WaitingStepResumer {
            private $resumed;

            public function __construct(array &$resumed)
            {
                $this->resumed = &$resumed;
            }

            public function resume($stepId, $port, array $outputs)
            {
                $this->resumed[] = [$stepId, $port, $outputs];
            }
        };
    }

    /**
     * Actor steps in memory; settle() moves and runs its callback without a database, rolling the move back
     * when the callback throws.
     *
     * @return ActorSteps
     */
    private function steps()
    {
        return new class extends ActorSteps {
            public $rows = [];

            /**
             * @var callable|null Runs once before the next transition, as another writer would.
             */
            public $race;

            public function create(array $step)
            {
                $this->rows[$step['id']] = $step + ['status' => 'pending'];
            }

            public function find($id)
            {
                return isset($this->rows[$id]) ? $this->rows[$id] : null;
            }

            public function transition($id, array $from, array $values)
            {
                if ($this->race !== null) {
                    $race = $this->race;
                    $this->race = null;
                    $race($this);
                }
                if (!isset($this->rows[$id]) || !in_array($this->rows[$id]['status'], $from, true)) {
                    return false;
                }
                $this->rows[$id] = $values + $this->rows[$id];

                return true;
            }

            public function settle($id, array $from, array $values, callable $then)
            {
                $before = $this->rows;
                $moved = $this->transition($id, $from, $values);
                try {
                    if ($moved) {
                        $then();
                    }
                } catch (\Throwable $e) {
                    $this->rows = $before;
                    throw $e;
                }

                return $moved;
            }
        };
    }

    /**
     * A record store with issue-1 (project-1) whose fields are subject, description, estimate, assignee, status
     * and the secure token.
     *
     * @return WorkflowRecords
     */
    private function records()
    {
        return new class extends WorkflowRecords {
            public $writes = [];

            public function find($model, $id)
            {
                return strtolower($model) === 'issue' && $id === 'issue-1'
                    ? $this->record('Issue', ['id' => 'issue-1', 'projectId' => 'project-1'])
                    : null;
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
                return [
                    'subject' => 'string', 'description' => 'string', 'estimate' => 'number', 'assignee' => 'string',
                    'status' => 'string', 'token' => 'string',
                ];
            }

            public function secureFields($model)
            {
                return ['token'];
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
