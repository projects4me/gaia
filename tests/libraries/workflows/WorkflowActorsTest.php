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
use Gaia\Libraries\Workflows\ActorStepTimeouts;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\ProjectMembers;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\UserReplies;
use Gaia\Libraries\Workflows\UserSelector;
use Gaia\Libraries\Workflows\UserTaskCompletion;
use Gaia\Libraries\Workflows\WaitingStepResumer;
use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the workflow actor steps: 'Run agent' and 'Ask a user'
 * (ActorCatalog), the runtime's claim and report (ActorStepReports), the
 * timeouts (ActorStepTimeouts) and the user's reply (UserReplies).
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Workflows
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowActorsTest extends TestCase
{
    /**
     * @var object The fake record store; `writes` lists [model, values, user].
     */
    private $records;

    /**
     * @var object The fake actor steps; `rows` by id.
     */
    private $steps;

    /**
     * @var array[] The answers handed to the engine: [stepId, port, outputs].
     */
    private $resumed = [];

    /**
     * @var ActorCatalog
     */
    private $actors;

    protected function setUp(): void
    {
        $this->records = $this->records();
        $this->steps = $this->steps();
        $users = new UserSelector(new class extends ProjectMembers {
            public function isMember($projectId, $userId)
            {
                return $projectId === 'project-1' && in_array($userId, ['user-owner', 'user-ada', 'user-agent'], true);
            }

            public function firstWithRole($projectId, $role)
            {
                return null;
            }

            public function sponsorOf($userId)
            {
                return null;
            }
        });
        $this->actors = new ActorCatalog(
            $this->records,
            $users,
            new ExpressionResolver($users->functions()),
            $this->steps
        );
    }

    public function testRunAgentRecordsAPendingStepAndAsksForTheAgentsRuntime()
    {
        $before = time();
        $context = $this->context();
        $outputs = $this->actors->actor('run_agent')->run([
            'agentId' => 'agent-1',
            'prompt' => 'Work on {issue.subject}',
            'session' => 'resume',
            'model' => 'opus',
            'claimTimeout' => '10',
            'timeout' => '60',
        ], $context);

        $step = $this->steps->rows['step-1'];
        $this->assertSame(
            ['step-1', 'run-1', 'wf-1', 'node-1', 'run_agent', 'user-agent', 'agent-1', 'project-1', 'issue', 'issue-1'],
            [
                $step['id'], $step['runId'], $step['workflowId'], $step['nodeId'], $step['kind'], $step['actorUserId'],
                $step['agentId'], $step['projectId'], $step['entityType'], $step['entityId'],
            ]
        );
        $this->assertSame(['Work on Ship it', 'resume', 'opus', 30], [$step['prompt'], $step['session'], $step['model'], $step['maxTurns']]);
        $this->assertSame('pending', $step['status']);
        $this->assertEqualsWithDelta($before + 600, strtotime($step['claimBy'] . ' UTC'), 5);
        $this->assertEqualsWithDelta($before + 3600, strtotime($step['finishBy'] . ' UTC'), 5);
        $this->assertSame([$step + ['delegable' => false]], array_map(function ($request) {
            return array_diff_key($request, ['delegable' => true]) + ['status' => 'pending', 'delegable' => $request['delegable']];
        }, $context->takeAgentRequests()));
        $this->assertSame(['agentId', 'actorUserId', 'claimBy', 'finishBy'], array_keys($outputs));
    }

    public function testRunAgentDefaultsToANewSessionTheAgentsTurnsAndTheDefaultDeadlines()
    {
        $before = time();
        $this->actors->actor('run_agent')->run(['agentId' => 'agent-1', 'maxTurns' => '12'], $this->context(null));

        $step = $this->steps->rows['step-1'];
        $this->assertSame(['new', null, 12, null, null, ''], [
            $step['session'], $step['model'], $step['maxTurns'], $step['entityType'], $step['entityId'], $step['prompt'],
        ]);
        $this->assertEqualsWithDelta($before + 15 * 60, strtotime($step['claimBy'] . ' UTC'), 5);
        $this->assertEqualsWithDelta($before + 240 * 60, strtotime($step['finishBy'] . ' UTC'), 5);
    }

    public function testRunAgentSaysWhetherAnyRuntimeMayTakeTheStep()
    {
        $context = $this->context();
        $this->actors->actor('run_agent')->run(['agentId' => 'agent-3'], $context);
        $this->actors->actor('run_agent')->run(['agentId' => 'agent-1'], $context);

        $this->assertSame([true, false], array_column($context->takeAgentRequests(), 'delegable'));
        $this->assertArrayNotHasKey('delegable', $this->steps->rows['step-1']);
    }

    public function testRunAgentRefusesAnAgentOutsideTheRunsProject()
    {
        try {
            $this->actors->actor('run_agent')->run(['agentId' => 'agent-2'], $this->context());
            $this->fail('An agent outside the project was asked to run.');
        } catch (WorkflowStepException $e) {
            $this->assertStringContainsString('not a member of the project', $e->getMessage());
        }
        $this->assertSame([], $this->steps->rows);
    }

    /**
     * @dataProvider badRunAgentConfigs
     */
    public function testRunAgentRefusesABadConfig(array $config, $message)
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage($message);

        $this->actors->actor('run_agent')->run($config + ['agentId' => 'agent-1'], $this->context());
    }

    /**
     * @return array
     */
    public static function badRunAgentConfigs()
    {
        return [
            'gone agent' => [['agentId' => 'agent-gone'], 'Agent agent-gone no longer exists.'],
            'session' => [['session' => 'fork'], 'config.session must be new or resume.'],
            'timeout' => [['timeout' => 'soon'], 'config.timeout must be a whole number above zero.'],
            'claim after finish' => [['claimTimeout' => '90', 'timeout' => '60'], 'config.claimTimeout must not be longer'],
            'turns' => [['maxTurns' => '-3'], 'config.maxTurns must be a whole number above zero.'],
        ];
    }

    public function testAskUserPostsTheQuestionAndWaitsForThatUser()
    {
        $context = $this->context('comment', 'comment-1');
        $outputs = $this->actors->actor('ask_user')->run(
            ['userId' => 'user-ada', 'question' => 'Ready to ship {issue.subject}?'],
            $context
        );

        $this->assertSame(
            [['Comment', ['comment' => 'Ready to ship Ship it?', 'relatedTo' => 'issue', 'relatedId' => 'issue-9'], 'user-owner']],
            $this->records->writes
        );
        $step = $this->steps->rows['step-1'];
        $this->assertSame(['ask_user', 'user-ada', 'issue', 'issue-9', 'Ready to ship Ship it?', 'pending'], [
            $step['kind'], $step['actorUserId'], $step['entityType'], $step['entityId'], $step['prompt'], $step['status'],
        ]);
        $this->assertSame(['userId' => 'user-ada', 'questionId' => 'comment-new'], $outputs);
        $this->assertSame([], $context->takeAgentRequests());
    }

    public function testAskUserNeedsAProjectMemberAndARecord()
    {
        try {
            $this->actors->actor('ask_user')->run(['userId' => 'user-stranger', 'question' => 'OK?'], $this->context());
            $this->fail('A stranger was asked.');
        } catch (WorkflowStepException $e) {
            $this->assertStringContainsString('not a member of the project', $e->getMessage());
        }

        $this->expectExceptionMessage('The event is not about a record.');
        $this->actors->actor('ask_user')->run(['userId' => 'user-ada', 'question' => 'OK?'], $this->context(null));
    }

    public function testTheAgentClaimsItsStepOnceThenReportsAndTheRunGoesOn()
    {
        $this->steps->rows['step-1'] = $this->agentStep('pending');
        $reports = $this->reports();

        $reports->update('step-1', 'user-agent', ['id' => 'step-1', 'status' => 'claimed']);
        $this->assertSame('claimed', $this->steps->rows['step-1']['status']);
        $this->assertNotNull($this->steps->rows['step-1']['claimedAt']);
        $this->assertRefused(409, function () use ($reports) {
            $reports->update('step-1', 'user-agent', ['status' => 'claimed']);
        });

        $reports->update('step-1', 'user-agent', ['outcome' => 'needs_input', 'comment' => 'Which API?']);
        $this->assertSame(['finished', 'needs_input', 'Which API?'], [
            $this->steps->rows['step-1']['status'], $this->steps->rows['step-1']['outcome'], $this->steps->rows['step-1']['comment'],
        ]);
        $this->assertSame([['step-1', 'needs_input', ['outcome' => 'needs_input', 'comment' => 'Which API?']]], $this->resumed);
        $this->assertRefused(409, function () use ($reports) {
            $reports->update('step-1', 'user-agent', ['outcome' => 'done']);
        });
        $this->assertCount(1, $this->resumed);
    }

    public function testAReportNeedsAClaimFirst()
    {
        $this->steps->rows['step-1'] = $this->agentStep('pending');

        $this->assertRefused(409, function () {
            $this->reports()->update('step-1', 'user-agent', ['outcome' => 'done']);
        });
        $this->assertSame([], $this->resumed);
    }

    /**
     * @dataProvider refusedUpdates
     */
    public function testUpdatesAreRefused($userId, array $update, $code, $stepId = 'step-1')
    {
        $this->steps->rows['step-1'] = $this->agentStep('claimed');
        $this->steps->rows['step-ask'] = ['id' => 'step-ask', 'kind' => 'ask_user', 'actorUserId' => 'user-agent', 'status' => 'pending'];

        $this->assertRefused($code, function () use ($stepId, $userId, $update) {
            $this->reports()->update($stepId, $userId, $update);
        });
        $this->assertSame('claimed', $this->steps->rows['step-1']['status']);
    }

    /**
     * @return array
     */
    public static function refusedUpdates()
    {
        return [
            'another user' => ['user-ada', ['outcome' => 'done'], 403],
            'unknown step' => ['user-agent', ['outcome' => 'done'], 404, 'step-gone'],
            'ask a user step' => ['user-agent', ['outcome' => 'done'], 422, 'step-ask'],
            'unknown outcome' => ['user-agent', ['outcome' => 'shipped'], 422],
            'other field' => ['user-agent', ['outcome' => 'done', 'prompt' => 'x'], 422],
            'nothing to do' => ['user-agent', ['status' => 'finished'], 422],
            'report with another status' => ['user-agent', ['outcome' => 'done', 'status' => 'claimed'], 422],
        ];
    }

    public function testAnUnclaimedStepTimesOutAtItsClaimDeadline()
    {
        $this->steps->rows['step-1'] = $this->agentStep('pending');
        $timeouts = new ActorStepTimeouts($this->steps, $this->resumer());

        $this->assertTrue($timeouts->claimDeadline('step-1', new \DateTimeImmutable('2026-10-30 09:00:05 UTC')));
        $this->assertFalse($timeouts->finishDeadline('step-1', new \DateTimeImmutable('2026-10-30 10:00:00 UTC')));

        $this->assertSame(
            ['timed_out', 'failed', '2026-10-30 09:00:05'],
            [
                $this->steps->rows['step-1']['status'],
                $this->steps->rows['step-1']['outcome'],
                $this->steps->rows['step-1']['finishedAt'],
            ]
        );
        $this->assertSame([[
            'step-1',
            'failed',
            [
                'outcome' => 'failed',
                'comment' => "The agent's runtime did not claim the step by 2026-10-30 09:00:00 UTC.",
                'timedOut' => true,
            ],
        ]], $this->resumed);
    }

    public function testAClaimedStepIsLeftByTheClaimTimerAndTimedOutByTheFinishTimer()
    {
        $this->steps->rows['step-1'] = ['finishBy' => '2026-10-30 10:00:00'] + $this->agentStep('claimed');
        $timeouts = new ActorStepTimeouts($this->steps, $this->resumer());

        $this->assertFalse($timeouts->claimDeadline('step-1', new \DateTimeImmutable('2026-10-30 09:00:00 UTC')));
        $this->assertSame([], $this->resumed);
        $this->assertSame('claimed', $this->steps->rows['step-1']['status']);

        $this->assertTrue($timeouts->finishDeadline('step-1', new \DateTimeImmutable('2026-10-30 10:00:00 UTC')));
        $this->assertSame('timed_out', $this->steps->rows['step-1']['status']);
        $this->assertSame(['step-1'], array_column($this->resumed, 0));
        $this->assertSame('The agent did not report by 2026-10-30 10:00:00 UTC.', $this->resumed[0][2]['comment']);
    }

    public function testTheFinishTimerStillTimesOutAStepClaimedWhileItRan()
    {
        $this->steps->rows['step-1'] = ['finishBy' => '2026-10-30 10:00:00'] + $this->agentStep('pending');
        $this->steps->race = function ($steps) {
            $steps->rows['step-1']['status'] = 'claimed';
        };
        $timeouts = new ActorStepTimeouts($this->steps, $this->resumer());

        $this->assertTrue($timeouts->finishDeadline('step-1', new \DateTimeImmutable('2026-10-30 10:00:00 UTC')));
        $this->assertSame('timed_out', $this->steps->rows['step-1']['status']);
        $this->assertSame('The agent did not report by 2026-10-30 10:00:00 UTC.', $this->resumed[0][2]['comment']);
    }

    public function testTheClaimTimerLeavesAStepClaimedWhileItRan()
    {
        $this->steps->rows['step-1'] = $this->agentStep('pending');
        $this->steps->race = function ($steps) {
            $steps->rows['step-1']['status'] = 'claimed';
        };
        $timeouts = new ActorStepTimeouts($this->steps, $this->resumer());

        $this->assertFalse($timeouts->claimDeadline('step-1', new \DateTimeImmutable('2026-10-30 09:00:05 UTC')));
        $this->assertSame('claimed', $this->steps->rows['step-1']['status']);
        $this->assertSame([], $this->resumed);
    }

    /**
     * @dataProvider settledSteps
     */
    public function testATimerOfAStepNoLongerWaitingDoesNothing($step)
    {
        $this->steps->rows['step-1'] = $step;
        $timeouts = new ActorStepTimeouts($this->steps, $this->resumer());
        $at = new \DateTimeImmutable('2026-10-30 12:00:00 UTC');

        $this->assertFalse($timeouts->claimDeadline('step-1', $at));
        $this->assertFalse($timeouts->finishDeadline('step-1', $at));
        $this->assertFalse($timeouts->finishDeadline('step-gone', $at));
        $this->assertSame($step, $this->steps->rows['step-1']);
        $this->assertSame([], $this->resumed);
    }

    /**
     * @return array
     */
    public static function settledSteps()
    {
        return [
            'finished' => [['outcome' => 'done'] + self::agentStep('finished')],
            'timed out' => [['outcome' => 'failed'] + self::agentStep('timed_out')],
            'ask a user step' => [['id' => 'step-1'] + self::askStep()],
        ];
    }

    public function testAskUserWithADeadlineStoresItAndAsksForItsTimer()
    {
        $context = $this->context('comment', 'comment-1');
        $outputs = $this->actors->actor('ask_user')->run(
            ['userId' => 'user-ada', 'question' => 'OK?', 'deadline' => 'PT1H'],
            $context
        );

        $finishBy = $this->steps->rows['step-1']['finishBy'];
        $this->assertEqualsWithDelta(time() + 3600, strtotime($finishBy . ' UTC'), 5);
        $this->assertSame($finishBy, $outputs['finishBy']);
        $this->assertSame([['id' => 'step-1', 'runId' => 'run-1', 'finishBy' => $finishBy]], $context->takeDeadlines());
    }

    public function testAskUserWithoutADeadlineQueuesNoTimer()
    {
        $context = $this->context('comment', 'comment-1');
        $this->actors->actor('ask_user')->run(['userId' => 'user-ada', 'question' => 'OK?'], $context);

        $this->assertArrayNotHasKey('finishBy', $this->steps->rows['step-1']);
        $this->assertSame([], $context->takeDeadlines());
    }

    public function testTheDeadlineTimesAnAskUserStepOutOnTheTimeoutPort()
    {
        $this->steps->rows['step-ask'] = ['finishBy' => '2026-10-30 10:00:00'] + $this->askStep();
        $timeouts = new ActorStepTimeouts($this->steps, $this->resumer());

        $this->assertTrue($timeouts->finishDeadline('step-ask', new \DateTimeImmutable('2026-10-30 10:00:01 UTC')));

        $this->assertSame(['timed_out', 'timeout'], [$this->steps->rows['step-ask']['status'], $this->steps->rows['step-ask']['outcome']]);
        $this->assertSame('timeout', $this->resumed[0][1]);
        $this->assertFalse($timeouts->finishDeadline('step-ask', new \DateTimeImmutable('2026-10-30 10:00:02 UTC')));
    }

    public function testAReplyCancelsTheDeadlineTimerInItsTransaction()
    {
        $this->steps->rows['step-ask'] = ['finishBy' => '2026-10-30 10:00:00'] + $this->askStep();
        $jobs = $this->createMock(\Gaia\Libraries\Runtime\JobQueue::class);
        $jobs->expects($this->once())->method('cancelLive')->with('actor-timeout:step-ask:finish');
        $replies = new UserReplies($this->steps, $this->resumer(), $jobs);

        $this->assertSame(1, $replies->commented('issue', 'issue-9', 'user-ada', 'comment-4', 'Yes'));
    }

    public function testALateReplyIsRefused()
    {
        $this->steps->rows['step-ask'] = ['status' => 'timed_out', 'finishedAt' => '2026-10-30 10:00:01'] + $this->askStep();
        $replies = new UserReplies($this->steps, $this->resumer());

        $replies->refuseLate('issue', 'issue-9', 'user-owner');
        $replies->refuseLate('issue', 'issue-8', 'user-ada');
        $this->expectException(\Gaia\Exception\Conflict::class);
        $this->expectExceptionMessage('timed out');
        $replies->refuseLate('issue', 'issue-9', 'user-ada');
    }

    public function testTheAskedUsersCommentAnswersTheStep()
    {
        $this->steps->rows['step-ask'] = $this->askStep();
        $replies = new UserReplies($this->steps, $this->resumer());

        $this->assertSame(0, $replies->commented('issue', 'issue-9', 'user-owner', 'comment-2', 'Me neither'));
        $this->assertSame(0, $replies->commented('wiki', 'issue-9', 'user-ada', 'comment-3', 'Wrong record'));
        $this->assertSame(1, $replies->commented('issue', 'issue-9', 'user-ada', 'comment-4', 'Yes, ship it'));
        $this->assertSame(0, $replies->commented('issue', 'issue-9', 'user-ada', 'comment-5', 'Again'));

        $this->assertSame([['step-ask', 'replied', ['userId' => 'user-ada', 'replyId' => 'comment-4', 'reply' => 'Yes, ship it']]], $this->resumed);
        $this->assertSame(['finished', 'replied'], [$this->steps->rows['step-ask']['status'], $this->steps->rows['step-ask']['outcome']]);
    }

    public function testReassigningTheRecordAnswersTheStep()
    {
        $this->steps->rows['step-ask'] = $this->askStep();
        $replies = new UserReplies($this->steps, $this->resumer());

        $this->assertSame(1, $replies->reassigned('issue', 'issue-9', 'user-owner'));

        $this->assertSame([['step-ask', 'reassigned', ['assigneeId' => 'user-owner']]], $this->resumed);
    }

    /**
     * @param  int      $code
     * @param  callable $update
     * @return void
     */
    private function assertRefused($code, callable $update)
    {
        try {
            $update();
            $this->fail("The update was not refused with {$code}.");
        } catch (ActorStepRefusal $refusal) {
            $this->assertSame($code, $refusal->getCode(), $refusal->getMessage());
        }
    }

    /**
     * @param  string $status
     * @return array
     */
    private static function agentStep($status)
    {
        return [
            'id' => 'step-1', 'kind' => 'run_agent', 'actorUserId' => 'user-agent', 'status' => $status,
            'claimBy' => '2026-10-30 09:00:00', 'finishBy' => '2026-10-30 13:00:00',
            'outcome' => null, 'comment' => null, 'claimedAt' => null, 'finishedAt' => null,
        ];
    }

    /**
     * @return array
     */
    private static function askStep()
    {
        return [
            'id' => 'step-ask', 'kind' => 'ask_user', 'actorUserId' => 'user-ada', 'status' => 'pending',
            'entityType' => 'issue', 'entityId' => 'issue-9',
        ];
    }

    /**
     * @param  string|null $type
     * @param  string|null $id
     * @return RunContext
     */
    private function context($type = 'issue', $id = 'issue-1')
    {
        $payload = ['projectId' => 'project-1', 'issue' => ['subject' => 'Ship it']];
        if ($type !== null) {
            $payload['resource'] = ['type' => $type, 'id' => $id];
        }
        $context = new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Triage', 'version' => 1], 'user-owner', $payload);
        $context->step = ['id' => 'step-1', 'nodeId' => 'node-1'];

        return $context;
    }

    /**
     * @return WaitingStepResumer
     */
    private function reports()
    {
        $resumer = $this->resumer();

        return new ActorStepReports($this->steps, $resumer, new UserTaskCompletion(
            new UserReplies($this->steps, $resumer),
            new WorkflowRecords(),
            new ProjectMembers(),
            new AclRecordWriteGuard(null)
        ));
    }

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
     * Actor steps in memory.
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

            public function timedOutUnanswered($entityType, $entityId, $userId)
            {
                foreach ($this->rows as $row) {
                    if (
                        $row['kind'] === 'ask_user' && $row['status'] === 'timed_out' && $row['entityType'] === $entityType
                        && $row['entityId'] === $entityId && $row['actorUserId'] === $userId
                    ) {
                        return $row;
                    }
                }

                return null;
            }

            public function waitingOn($entityType, $entityId)
            {
                return array_values(array_filter($this->rows, function ($row) use ($entityType, $entityId) {
                    return $row['kind'] === 'ask_user' && $row['status'] === 'pending'
                        && $row['entityType'] === $entityType && $row['entityId'] === $entityId;
                }));
            }
        };
    }

    /**
     * A record store with agent-1 (user-agent, 30 turns), issue-1 and
     * comment-1 (on issue-9).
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
                    'Agent' => [
                        'agent-1' => ['id' => 'agent-1', 'userId' => 'user-agent', 'maxTurns' => 30],
                        'agent-2' => ['id' => 'agent-2', 'userId' => 'user-stranger', 'maxTurns' => 30],
                        'agent-3' => [
                            'id' => 'agent-3', 'userId' => 'user-agent', 'maxTurns' => 30, 'delegationScopes' => '["issue.*"]',
                        ],
                    ],
                    'Issue' => ['issue-1' => ['id' => 'issue-1', 'projectId' => 'project-1']],
                    'Comment' => ['comment-1' => ['id' => 'comment-1', 'relatedTo' => 'issue', 'relatedId' => 'issue-9']],
                ];

                return isset($rows[$model][$id]) ? $this->record($model, $rows[$model][$id]) : null;
            }

            public function create($model, array $values, $userId)
            {
                $this->writes[] = [$model, $values, $userId];
                return $this->record($model, ['id' => strtolower($model) . '-new'] + $values);
            }

            public function modelName($record)
            {
                return $record->model;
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
