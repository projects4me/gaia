<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\EventOrigin;
use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ActorCatalog;
use Gaia\Libraries\Workflows\AgentRunRequests;
use Gaia\Libraries\Workflows\CascadeLimits;
use Gaia\Libraries\Workflows\LoopGuard;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\RunJournal;
use Gaia\Libraries\Workflows\WorkflowAction;
use Gaia\Libraries\Workflows\WorkflowChangeEvents;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowRunEvents;
use Gaia\Libraries\Workflows\WorkflowRunner;
use Gaia\Libraries\Workflows\WorkflowVersionGraph;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WorkflowRunner and LoopGuard: the path a run takes, the
 * run history it writes, failures, and the guard against loops.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Workflows
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowRunnerTest extends TestCase
{
    /**
     * @var array The run history written: runs, steps, finished; and the
     *            journal calls that fail (start, step:<nodeId>, finish).
     */
    private $journal = ['runs' => [], 'steps' => [], 'finished' => [], 'fail' => []];

    /**
     * @var array[] The actions carried out: [kind, config, acting user].
     */
    private $carriedOut = [];

    /**
     * @var array The run context's versionId each action saw.
     */
    private $versionsSeen = [];

    /**
     * @var array[] The change events raised: [record, on, origin].
     */
    private $raised = [];

    /**
     * @var array[] The actor steps started: [kind, config, step].
     */
    private $started = [];

    /**
     * @var array[] The steps the agents' runtimes were told about.
     */
    private $requested = [];

    /**
     * @var array The runs announced as ended.
     */
    private $ended = [];

    /**
     * @var bool Whether announcing a run's end throws.
     */
    private $announceFails = false;

    private const PAYLOAD = [
        'eventId' => 'event-1',
        'eventName' => 'issue.status.changed',
        'projectId' => 'project-1',
        'resource' => ['type' => 'issue', 'id' => 'issue-1'],
        'issue' => ['subject' => 'Ship it'],
        'changes' => ['status' => ['before' => 'New', 'after' => 'In Progress']],
    ];

    public function testARunFollowsThePortsToTheEndAndWritesEachStep()
    {
        $this->runner($this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('filter', 'condition', 'filter', ['conditions' => [
                ['field' => 'changes.status.after', 'operator' => 'equals', 'value' => 'In Progress'],
            ]]),
            $this->node('comment', 'action', 'add_comment', ['body' => 'Started: {issue.subject}']),
            $this->node('end', 'action', 'end'),
        ], [
            ['trigger', 'next', 'filter'],
            ['filter', 'pass', 'comment'],
            ['comment', 'next', 'end'],
        ]))->start('wf-1', 'trigger', self::PAYLOAD);

        $run = $this->journal['runs'][0];
        $this->assertSame(['wf-1', 4, 'version-1', 'trigger', 'issue.status.changed', 'project-1', null, 0], [
            $run['workflowId'], $run['workflowVersion'], $run['workflowVersionId'], $run['triggerNodeId'],
            $run['eventName'],
            $run['projectId'], $run['parentRunId'], $run['depth'],
        ]);
        $this->assertSame(self::PAYLOAD, $run['inputs']);

        $steps = $this->journal['steps'];
        $this->assertSame([1, 2, 3, 4], array_column($steps, 'sequence'));
        $this->assertSame(['trigger', 'filter', 'comment', 'end'], array_column($steps, 'nodeId'));
        $this->assertSame(['next', 'pass', 'next', null], array_column($steps, 'port'));
        $this->assertSame(['completed', 'completed', 'completed', 'completed'], array_column($steps, 'status'));
        $this->assertSame(['body' => 'Started: Ship it'], $steps[2]['inputs']);
        $this->assertSame(['entityId' => 'comment-1'], $steps[2]['outputs']);
        $this->assertSame([['run-1', 'completed', null]], $this->journal['finished']);

        $this->assertSame([['add_comment', ['body' => 'Started: {issue.subject}'], 'user-owner']], $this->carriedOut);
        $this->assertCount(1, $this->raised);
        $this->assertSame('create', $this->raised[0][1]);
        $this->assertSame(['type' => 'run', 'id' => 'run-1', 'chain' => [], 'depth' => 1], $this->raised[0][2]);
    }

    /**
     * The draft can be edited while a version is active; a run is pinned to its version and executes that graph.
     *
     * @return void
     */
    public function testARunPinnedToAVersionKeepsExecutingItWhileTheDraftIsEdited()
    {
        $published = $this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('comment', 'action', 'add_comment', ['body' => 'version one']),
        ], [['trigger', 'next', 'comment']]);
        $edited = $this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('comment', 'action', 'add_comment', ['body' => 'edited draft']),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'comment'], ['comment', 'next', 'end']]);

        $this->runner($published, ['id' => 'version-1', 'number' => 1], $edited)
            ->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame('version-1', $this->journal['runs'][0]['workflowVersionId']);
        $this->assertSame([['add_comment', ['body' => 'version one'], 'user-owner']], $this->carriedOut);
        $this->assertSame(['version-1'], $this->versionsSeen, 'the first segment runs with the pinned version (D-017)');
        $this->assertSame(['trigger', 'comment'], array_column($this->journal['steps'], 'nodeId'));
        $this->assertSame([['run-1', 'completed', null]], $this->journal['finished']);
    }

    public function testAPortWithNoEdgeCompletesTheRun()
    {
        $this->runner($this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('filter', 'condition', 'filter', ['conditions' => [
                ['field' => 'changes.status.after', 'operator' => 'equals', 'value' => 'Done'],
            ]]),
            $this->node('comment', 'action', 'add_comment', ['body' => 'x']),
        ], [['trigger', 'next', 'filter'], ['filter', 'pass', 'comment']]))->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame(['next', 'fail'], array_column($this->journal['steps'], 'port'));
        $this->assertSame([], $this->carriedOut);
        $this->assertSame([['run-1', 'completed', null]], $this->journal['finished']);
    }

    public function testAFailingStepFailsTheRun()
    {
        $this->runner($this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('assign', 'action', 'assign', ['assigneeId' => 'user-stranger']),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'assign'], ['assign', 'next', 'end']]))->start('wf-1', 'trigger', self::PAYLOAD);

        $steps = $this->journal['steps'];
        $this->assertCount(2, $steps);
        $this->assertSame('failed', $steps[1]['status']);
        $this->assertNull($steps[1]['port']);
        $this->assertSame('user-stranger is not a member', $steps[1]['error']);
        $this->assertSame([['run-1', 'failed', 'user-stranger is not a member']], $this->journal['finished']);
    }

    public function testACompletedRunIsAnnouncedOnce()
    {
        $this->runner($this->commentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([[
            'runId' => 'run-1',
            'workflowId' => 'wf-1',
            'projectId' => 'project-1',
            'status' => 'completed',
            'test' => false,
            'entityType' => 'issue',
            'entityId' => 'issue-1',
        ]], $this->ended);
    }

    public function testAFailedRunIsAnnounced()
    {
        $this->journal['fail'] = ['step:agent'];

        $this->runner($this->agentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame(['failed'], array_column($this->ended, 'status'));
    }

    public function testAWaitingRunIsNotAnnouncedUntilItEnds()
    {
        $this->runner($this->agentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([], $this->ended);
    }

    public function testARunStillEndsWhenItsAnnouncementFails()
    {
        $this->announceFails = true;

        $this->runner($this->commentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([['run-1', 'completed', null]], $this->journal['finished']);
    }

    public function testAnActorStepLeavesTheRunWaiting()
    {
        $this->runner($this->agentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([['run-1', 'waiting', null]], $this->journal['finished']);
        $step = $this->journal['steps'][1];
        $this->assertSame(['agent', 'waiting', null], [$step['nodeId'], $step['status'], $step['port']]);
        $this->assertSame(['requested' => 'agent-1'], $step['outputs']);
        $this->assertNotEmpty($step['id']);
        $this->assertSame([['id' => $step['id']]], $this->requested);
        $this->assertSame(
            ['run_agent', ['agentId' => 'agent-1'], ['id' => $step['id'], 'nodeId' => 'agent']],
            $this->started[0]
        );
    }

    public function testNoAgentIsToldWhenTheRunCannotBeSavedAsWaiting()
    {
        $this->journal['fail'] = ['step:agent'];

        $this->runner($this->agentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([['run-1', 'failed', 'journal down']], $this->journal['finished']);
        $this->assertSame([], $this->requested);
    }

    public function testACycleEndsAfterTheStepLimit()
    {
        $this->runner($this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('filter', 'condition', 'filter', ['conditions' => [
                ['field' => 'projectId', 'operator' => 'notEmpty'],
            ]]),
        ], [['trigger', 'next', 'filter'], ['filter', 'pass', 'filter']]))->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertCount(CascadeLimits::maxRunSteps(), $this->journal['steps']);
        $this->assertSame('failed', $this->journal['finished'][0][1]);
    }

    public function testAnInactiveOrMissingWorkflowDoesNotRun()
    {
        $this->runner($this->graph([], [], 'Disabled'))->start('wf-1', 'trigger', self::PAYLOAD);
        $this->runner($this->graph([], [], null))->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([], $this->journal['runs']);
    }

    public function testChangesAreMadeAsTheCreatorWhenTheWorkflowHasNoOwner()
    {
        $graph = $this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('comment', 'action', 'add_comment', ['body' => 'x']),
        ], [['trigger', 'next', 'comment']], 'Active', null);

        $this->runner($graph)->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame('user-creator', $this->carriedOut[0][2]);
    }

    public function testAWorkflowWithNoPublishedVersionStartsNoRun()
    {
        $this->runner($this->commentGraph(), null)->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([], $this->journal['runs']);
        $this->assertSame([], $this->carriedOut);
    }

    public function testAWorkflowTheJournalCannotStartIsSkipped()
    {
        $this->journal['fail'] = ['start'];

        $this->runner($this->commentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertSame([], $this->carriedOut);
    }

    public function testChangeEventsGoOutWhenTheJournalCannotRecordTheStep()
    {
        $this->journal['fail'] = ['step:comment'];

        $this->runner($this->commentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertCount(1, $this->raised);
        $this->assertSame([['run-1', 'failed', 'journal down']], $this->journal['finished']);
    }

    public function testARunTheJournalCannotFinishDoesNotStopTheCaller()
    {
        $this->journal['fail'] = ['finish'];

        $this->runner($this->commentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertCount(2, $this->journal['steps']);
        $this->assertSame([], $this->journal['finished']);
    }

    public function testAWorkflowIsNotTriggeredByItsOwnRun()
    {
        $graph = $this->graph([$this->node('trigger', 'trigger', 'issue.status.changed')], []);
        $ownChange = self::PAYLOAD + [LoopGuard::KEY => [
            'id' => 'run-1', 'chain' => ['run-0', 'run-1'], 'workflowIds' => ['wf-0', 'wf-1'], 'depth' => 2,
        ]];

        $this->runner($graph)->start('wf-1', 'trigger', $ownChange);
        $this->assertSame([], $this->journal['runs']);

        $this->runner($graph)->start('wf-2', 'trigger', $ownChange);
        $run = $this->journal['runs'][0];
        $this->assertSame(['run-1', 'run-0', 2], [$run['parentRunId'], $run['chain'], $run['depth']]);
    }

    public function testARunNoRunCausedStartsItsOwnChain()
    {
        $this->runner($this->commentGraph())->start('wf-1', 'trigger', self::PAYLOAD);

        $this->assertNull($this->journal['runs'][0]['chain'], 'the journal makes the run its own root');
        $this->assertNull(LoopGuard::root(self::PAYLOAD));
    }

    public function testOnlyAWorkflowThatAllowsItIsTriggeredByAnotherRun()
    {
        $guard = new LoopGuard(5);
        $byRun = [LoopGuard::KEY => ['id' => 'run-0', 'chain' => ['run-0'], 'workflowIds' => ['wf-0'], 'depth' => 1]];
        $closed = ['id' => 'wf-1', 'allowWorkflowTriggers' => false, 'selfTriggerLimit' => 3];

        $this->assertSame(LoopGuard::CASCADE_DISABLED, $guard->refusal($closed, $byRun));
        $this->assertNull($guard->refusal($closed, self::PAYLOAD), 'a person or a schedule always starts it');
        $this->assertNull($guard->refusal(['allowWorkflowTriggers' => true] + $closed, $byRun));
    }

    public function testAWorkflowStartsAgainInItsChainOnlyUpToItsSelfTriggerLimit()
    {
        $guard = new LoopGuard(5);
        $workflow = ['id' => 'wf-1', 'allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0];
        $once = [LoopGuard::KEY => ['id' => 'run-0', 'chain' => ['run-0'], 'workflowIds' => ['wf-1'], 'depth' => 1]];
        $twice = [LoopGuard::KEY => [
            'id' => 'run-1', 'chain' => ['run-0', 'run-1'], 'workflowIds' => ['wf-1', 'wf-1'], 'depth' => 2,
        ]];

        $this->assertSame(LoopGuard::SELF_TRIGGER, $guard->refusal($workflow, $once), '0 refuses any self-trigger');
        $workflow['selfTriggerLimit'] = 1;
        $this->assertNull($guard->refusal($workflow, $once));
        $this->assertSame(LoopGuard::SELF_TRIGGER, $guard->refusal($workflow, $twice));
        $workflow['selfTriggerLimit'] = 2;
        $this->assertNull($guard->refusal($workflow, $twice));
    }

    public function testRunsNestOnlyToTheDepthLimit()
    {
        $guard = new LoopGuard(4);
        $workflow = ['id' => 'wf-1', 'allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0];
        $deep = [LoopGuard::KEY => ['id' => 'run-0', 'chain' => ['run-0'], 'workflowIds' => ['wf-0'], 'depth' => 4]];

        $this->assertNull($guard->refusal($workflow, []));
        $this->assertNull($guard->refusal($workflow, $deep));

        $deep[LoopGuard::KEY]['depth']++;
        $this->assertSame(LoopGuard::DEPTH, $guard->refusal($workflow, $deep));
        $this->assertSame(
            ['reason' => LoopGuard::DEPTH, 'workflowId' => 'wf-1', 'chain' => 'run-0'],
            LoopGuard::refusalContext(LoopGuard::DEPTH, 'wf-1', $deep)
        );

        $context = new RunContext('run-1', ['id' => 'wf-1'], 'user-owner', $deep);
        $this->assertSame(
            ['type' => 'run', 'id' => 'run-1', 'chain' => ['run-0'], 'depth' => 6],
            $guard->origin($context)->toArray()
        );
    }

    public function testTheDepthLimitIsConfiguredUpToTheSystemMaximum()
    {
        $this->assertSame(CascadeLimits::DEFAULT_MAX_DEPTH, CascadeLimits::capped(null));
        $this->assertSame(CascadeLimits::DEFAULT_MAX_DEPTH, CascadeLimits::capped('deep'));
        $this->assertSame(7, CascadeLimits::capped('7'));
        $this->assertSame(CascadeLimits::SYSTEM_MAX_DEPTH, CascadeLimits::capped(50));
        $this->assertSame(CascadeLimits::DEFAULT_MAX_DEPTH, CascadeLimits::capped('-1'));
        $this->assertSame(CascadeLimits::SYSTEM_MAX_DEPTH, CascadeLimits::capped('11'));
        $this->assertSame(0, CascadeLimits::capped('0'));

        $workflow = ['id' => 'wf-1', 'allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0];
        $atSystemMax = [LoopGuard::KEY => ['id' => 'run-0', 'workflowIds' => [], 'depth' => CascadeLimits::SYSTEM_MAX_DEPTH + 1]];
        $this->assertSame(LoopGuard::DEPTH, (new LoopGuard(50))->refusal($workflow, $atSystemMax));
    }

    /**
     * @param  WorkflowGraphReader $graph
     * @param  array|null          $version The workflow's latest published version (id, number); none when null.
     * @param  WorkflowGraphReader|null $draft The draft the workflow's rows hold now; the published graph when null.
     * @return WorkflowRunner
     */
    private function runner(
        WorkflowGraphReader $graph,
        ?array $version = ['id' => 'version-1', 'number' => 4],
        ?WorkflowGraphReader $draft = null
    )
    {
        $journal = new class ($this->journal) extends RunJournal {
            private $written;

            public function __construct(array &$written)
            {
                $this->written = &$written;
            }

            public function start(array $run)
            {
                $this->failIf('start');
                $this->written['runs'][] = $run;
                return 'run-' . count($this->written['runs']);
            }

            public function step($runId, array $step)
            {
                $this->failIf('step:' . $step['nodeId']);
                $this->written['steps'][] = $step;
            }

            public function finish($runId, $status, $error = null)
            {
                $this->failIf('finish');
                $this->written['finished'][] = [$runId, $status, $error];
            }

            private function failIf($call)
            {
                if (in_array($call, $this->written['fail'], true)) {
                    throw new \RuntimeException('journal down');
                }
            }
        };

        $actions = new class ($this->carriedOut, $this->versionsSeen) extends ActionCatalog {
            private $carriedOut;
            private $versionsSeen;

            public function __construct(array &$carriedOut, array &$versionsSeen)
            {
                $this->carriedOut = &$carriedOut;
                $this->versionsSeen = &$versionsSeen;
            }

            public function action($kind)
            {
                $carriedOut = &$this->carriedOut;
                $versionsSeen = &$this->versionsSeen;
                return new class ($kind, $carriedOut, $versionsSeen) extends WorkflowAction {
                    private $kind;
                    private $carriedOut;
                    private $versionsSeen;

                    public function __construct($kind, array &$carriedOut, array &$versionsSeen)
                    {
                        $this->kind = $kind;
                        $this->carriedOut = &$carriedOut;
                        $this->versionsSeen = &$versionsSeen;
                    }

                    public function run(array $config, RunContext $context)
                    {
                        $this->versionsSeen[] = $context->versionId;
                        if (isset($config['assigneeId'])) {
                            throw new WorkflowStepException("{$config['assigneeId']} is not a member");
                        }
                        $this->carriedOut[] = [$this->kind, $config, $context->actingUserId];
                        $context->changed(new \stdClass(), 'create');
                        return ['entityId' => 'comment-1'];
                    }
                };
            }
        };

        $events = new class ($this->raised) implements WorkflowChangeEvents {
            private $raised;

            public function __construct(array &$raised)
            {
                $this->raised = &$raised;
            }

            public function changed($record, $on, EventOrigin $origin)
            {
                $this->raised[] = [$record, $on, $origin->toArray()];
            }
        };

        $actors = new class ($this->started) extends ActorCatalog {
            private $started;

            public function __construct(array &$started)
            {
                $this->started = &$started;
            }

            public function actor($kind)
            {
                $started = &$this->started;
                return new class ($kind, $started) extends WorkflowAction {
                    private $kind;
                    private $started;

                    public function __construct($kind, array &$started)
                    {
                        $this->kind = $kind;
                        $this->started = &$started;
                    }

                    public function run(array $config, RunContext $context)
                    {
                        $this->started[] = [$this->kind, $config, $context->step];
                        $context->requestAgent(['id' => $context->step['id']]);
                        return ['requested' => $config['agentId']];
                    }
                };
            }
        };

        $requests = new class ($this->requested) implements AgentRunRequests {
            private $requested;

            public function __construct(array &$requested)
            {
                $this->requested = &$requested;
            }

            public function requested(array $step)
            {
                $this->requested[] = $step;
            }
        };

        $runEvents = new class ($this->ended, $this->announceFails) implements WorkflowRunEvents {
            private $ended;
            private $fails;

            public function __construct(array &$ended, $fails)
            {
                $this->ended = &$ended;
                $this->fails = $fails;
            }

            public function finished(array $run)
            {
                if ($this->fails) {
                    throw new \RuntimeException('hermes down');
                }
                $this->ended[] = $run;
            }
        };

        // The published version holds the fake's graph: a run reads it by the version's id.
        $versions = new class ($graph, $version) extends WorkflowVersionGraph {
            private $graph;
            private $version;

            public function __construct(WorkflowGraphReader $graph, ?array $version)
            {
                $this->graph = $graph;
                $this->version = $version;
            }

            public function latest($workflowId)
            {
                return $this->version;
            }

            public function nodes($versionId)
            {
                return $this->version !== null && $versionId === $this->version['id'] ? $this->graph->nodes('') : [];
            }

            public function edges($versionId)
            {
                return $this->version !== null && $versionId === $this->version['id'] ? $this->graph->edges('') : [];
            }
        };

        return new WorkflowRunner(
            $events,
            $draft ?? $graph,
            $journal,
            $actions,
            null,
            $actors,
            $requests,
            $runEvents,
            $versions
        );
    }

    /**
     * A trigger, a 'Run agent' step, and on 'done' a comment and the end.
     *
     * @param  string $status
     * @return WorkflowGraphReader
     */
    private function agentGraph($status = 'Active')
    {
        return $this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('agent', 'actor', 'run_agent', ['agentId' => 'agent-1']),
            $this->node('comment', 'action', 'add_comment', ['body' => 'Agent said: {step.comment}']),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'agent'], ['agent', 'done', 'comment'], ['comment', 'next', 'end']], $status);
    }

    /**
     * A trigger followed by one comment.
     *
     * @return WorkflowGraphReader
     */
    private function commentGraph()
    {
        return $this->graph([
            $this->node('trigger', 'trigger', 'issue.status.changed'),
            $this->node('comment', 'action', 'add_comment', ['body' => 'x']),
        ], [['trigger', 'next', 'comment']]);
    }

    /**
     * @param  array       $nodes
     * @param  array       $edges [from, port, to]
     * @param  string|null $status  null when the workflow is gone
     * @param  string|null $ownerId
     * @return WorkflowGraphReader
     */
    private function graph(array $nodes, array $edges, $status = 'Active', $ownerId = 'user-owner')
    {
        $workflow = $status === null ? null : [
            'id' => 'wf-1', 'name' => 'Triage', 'status' => $status, 'version' => 4,
            'ownerId' => $ownerId, 'createdUser' => 'user-creator',
            'allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0,
        ];
        $edges = array_map(function ($edge) {
            return ['id' => implode('-', $edge), 'fromNodeId' => $edge[0], 'fromPort' => $edge[1], 'toNodeId' => $edge[2]];
        }, $edges);

        return new class ($workflow, $nodes, $edges) extends WorkflowGraphReader {
            private $workflow;
            private $nodes;
            private $edges;

            public function __construct($workflow, array $nodes, array $edges)
            {
                $this->workflow = $workflow;
                $this->nodes = $nodes;
                $this->edges = $edges;
            }

            public function workflow($workflowId)
            {
                return $this->workflow === null ? null : ['id' => $workflowId] + $this->workflow;
            }

            public function nodes($workflowId)
            {
                return $this->nodes;
            }

            public function edges($workflowId)
            {
                return $this->edges;
            }
        };
    }

    /**
     * @param  string $id
     * @param  string $category
     * @param  string $kind
     * @param  array  $config
     * @return array
     */
    private function node($id, $category, $kind, array $config = [])
    {
        return ['id' => $id, 'name' => $id, 'category' => $category, 'kind' => $kind, 'config' => $config];
    }
}
