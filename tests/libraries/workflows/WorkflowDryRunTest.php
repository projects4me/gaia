<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ConditionEvaluator;
use Gaia\Libraries\Workflows\DryRunCalls;
use Gaia\Libraries\Workflows\DryRunRefusal;
use Gaia\Libraries\Workflows\DryRunStep;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\SubProcessCall;
use Gaia\Libraries\Workflows\WorkflowAction;
use Gaia\Libraries\Workflows\WorkflowDryRun;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Gaia\Libraries\Workflows\WorkflowTimer;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WorkflowDryRun, DryRunStep and DryRunCalls: the trace a dry run gives for linear, parallel, waiting
 * and calling workflows, with the actions only previewed (their run() fails the test) and refused nodes refused.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunTest extends TestCase
{
    private const PAYLOAD = [
        'eventName' => 'issue.modified',
        'projectId' => 'project-1',
        'resource' => ['type' => 'issue', 'id' => 'issue-1'],
        'issue' => ['subject' => 'Ship it', 'status' => 'New'],
    ];

    /**
     * @var InMemoryWorkflowDrafts
     */
    private $drafts;

    /**
     * @var InMemoryWorkflowVersions
     */
    private $versions;

    /**
     * @var array[] The previews the fake actions made: kind, config.
     */
    private $previews = [];

    protected function setUp(): void
    {
        $this->drafts = new InMemoryWorkflowDrafts();
        $this->versions = new InMemoryWorkflowVersions();
    }

    public function testALinearWorkflowRunsItsConditionsAndPreviewsItsWrites()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('filter', 'condition', 'filter', ['conditions' => [
                ['field' => 'issue.status', 'operator' => 'equals', 'value' => 'New'],
            ]]),
            $this->node('status', 'action', 'set_status', ['status' => 'Open']),
            $this->node('end', 'action', 'end'),
            $this->node('stop', 'action', 'end'),
        ], [
            ['trigger', 'next', 'filter'],
            ['filter', 'pass', 'status'],
            ['filter', 'fail', 'stop'],
            ['status', 'next', 'end'],
        ]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('completed', $run['status']);
        $this->assertNull($run['error']);
        $this->assertSame(['trigger', 'filter', 'status', 'end'], $run['path']);
        $this->assertSame(['next', 'pass', 'next', null], array_column($run['steps'], 'port'));
        $this->assertSame(['pure', 'pure', 'internal_write', 'pure'], array_column($run['steps'], 'effectClass'));
        $this->assertSame([1, 2, 3, 4], array_column($run['steps'], 'sequence'));
        $this->assertCount(1, array_unique(array_column($run['steps'], 'tokenId')));
        $this->assertSame(
            ['type' => 'preview', 'change' => [
                'model' => 'Issue', 'id' => 'issue-1', 'fields' => ['status' => ['before' => 'New', 'after' => 'Open']],
            ]],
            $run['steps'][2]['effect']
        );
        $this->assertSame(['status' => 'Open'], $run['steps'][2]['inputs']);
        $this->assertSame([['set_status', ['status' => 'Open']]], $this->previews);
        $this->assertSame([], $run['validationErrors']);
        $this->assertNull($run['versionId']);
    }

    public function testASplitRunsEachBranchAsATokenAndTheJoinGoesOnOnce()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('split', 'flow', 'parallel_split'),
            $this->node('a', 'action', 'set_status', ['status' => 'Open']),
            $this->node('b', 'action', 'add_comment', ['body' => 'On {issue.subject}']),
            $this->node('join', 'flow', 'join', ['mode' => 'all']),
            $this->node('end', 'action', 'end'),
        ], [
            ['trigger', 'next', 'split'],
            ['split', 'out', 'a'],
            ['split', 'out', 'b'],
            ['a', 'next', 'join'],
            ['b', 'next', 'join'],
            ['join', 'done', 'end'],
        ]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['trigger', 'split', 'a', 'b', 'join', 'end'], $run['path']);
        $this->assertSame(
            ['completed', 'completed', 'completed', 'completed', 'arrived', 'completed', 'completed'],
            array_column($run['steps'], 'status')
        );
        $this->assertSame(['arrived' => 1, 'needed' => 2], $run['steps'][4]['outputs']);
        $this->assertNotSame($run['steps'][2]['tokenId'], $run['steps'][3]['tokenId']);
        $this->assertNotSame($run['steps'][1]['tokenId'], $run['steps'][2]['tokenId']);
        $this->assertSame('done', $run['steps'][5]['port']);
        $this->assertSame(['body' => 'On Ship it'], $run['steps'][3]['inputs']);
        $this->assertSame(['set_status', 'add_comment'], array_column($this->previews, 0));
    }

    public function testAJoinOnAnyAbsorbsTheLaterBranch()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('split', 'flow', 'parallel_split'),
            $this->node('join', 'flow', 'join', ['mode' => 'any']),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'split'], ['split', 'out', 'join'], ['split', 'out', 'join'], ['join', 'done', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame(['trigger', 'split', 'join', 'end'], $run['path']);
        $this->assertSame(['absorbed' => true], $run['steps'][3]['outputs']);
        $this->assertSame('arrived', $run['steps'][3]['status']);
    }

    public function testAnAskUserStepRecordsTheWaitAndGoesOnByTheChosenOutcomeWithItsAnswer()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('ask', 'actor', 'ask_user', ['userId' => 'user-1', 'question' => 'Ship {issue.subject}?']),
            $this->node('yes', 'action', 'add_comment', ['body' => 'Said {step.reply}']),
            $this->node('other', 'action', 'end'),
        ], [['trigger', 'next', 'ask'], ['ask', 'replied', 'other'], ['ask', 'reassigned', 'yes']]);
        $dryRun = $this->dryRun();

        $run = $dryRun->run('wf-1', null, self::PAYLOAD, null, [
            'ask' => ['port' => 'reassigned', 'outputs' => ['reply' => 'later']],
        ]);

        $this->assertSame(['trigger', 'ask', 'yes'], $run['path']);
        $this->assertSame([
            'type' => 'wait',
            'kind' => 'ask_user',
            'request' => ['userId' => 'user-1', 'question' => 'Ship Ship it?'],
            'outcome' => 'reassigned',
        ], $run['steps'][1]['effect']);
        $this->assertSame(['reply' => 'later'], $run['steps'][1]['outputs']);
        $this->assertSame(['body' => 'Said later'], $run['steps'][2]['inputs']);
        $this->assertSame(['reply' => 'later'], $run['answer']);

        $this->assertSame(['trigger', 'ask', 'other'], $dryRun->run('wf-1', null, self::PAYLOAD)['path']);

        $bad = $dryRun->run('wf-1', null, self::PAYLOAD, null, ['ask' => 'nope']);
        $this->assertSame('failed', $bad['status']);
        $this->assertTrue($bad['refused']);
        $this->assertSame("Step ask has no outcome 'nope'.", $bad['error']);
    }

    public function testAnAgentStepRecordsItsRequestAndATimerItsWait()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('agent', 'actor', 'run_agent', ['agentId' => 'agent-1', 'prompt' => 'Fix {issue.subject}']),
            $this->node('wait', 'timer', 'delay', ['duration' => 'PT2H']),
        ], [['trigger', 'next', 'agent'], ['agent', 'blocked', 'wait']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD, null, ['agent' => 'blocked']);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['trigger', 'agent', 'wait'], $run['path']);
        $this->assertSame('agent', $run['steps'][1]['effectClass']);
        $this->assertSame('agent_request', $run['steps'][1]['effect']['type']);
        $this->assertSame(['agentId' => 'agent-1', 'prompt' => 'Fix Ship it'], $run['steps'][1]['effect']['request']);
        $this->assertSame('wait', $run['steps'][2]['effectClass']);
        $this->assertSame('done', $run['steps'][2]['port']);
        $this->assertSame($run['steps'][2]['outputs']['dueAt'], $run['steps'][2]['effect']['until']);
    }

    public function testASubProcessDryRunsTheCalledVersionAndHandsBackItsOutputs()
    {
        $called = $this->publishCalled('wf-2');
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('call', 'flow', 'sub_process', ['workflowId' => 'wf-2', 'inputs' => ['title' => '{issue.subject}']]),
            $this->node('after', 'action', 'add_comment', ['body' => 'Got {step.result}']),
        ], [['trigger', 'next', 'call'], ['call', 'done', 'after']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['trigger', 'call', 'after'], $run['path']);
        $call = $run['steps'][1];
        $this->assertSame('done', $call['port']);
        $this->assertSame(['result' => 'Ship it!'], $call['outputs']);
        $this->assertSame('call', $call['effect']['type']);
        $this->assertSame($called['id'], $call['effect']['versionId']);
        $this->assertSame(1, $call['effect']['version']);
        $this->assertSame(['called', 'comment'], $call['effect']['run']['path']);
        $this->assertSame('completed', $call['effect']['run']['status']);
        $this->assertSame(['body' => 'Ship it'], $call['effect']['run']['steps'][1]['inputs']);
        $this->assertSame(['body' => 'Got Ship it!'], $run['steps'][2]['inputs']);
        $this->assertSame(['add_comment', 'add_comment'], array_column($this->previews, 0));
    }

    public function testALoopDryRunsTheCalledVersionPerItem()
    {
        $this->publishCalled('wf-2', ['item', 'index']);
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('loop', 'flow', 'loop_over', ['items' => ['a', 'b'], 'workflowId' => 'wf-2']),
        ], [['trigger', 'next', 'loop']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $loop = $run['steps'][1];
        $this->assertSame('done', $loop['port']);
        $this->assertSame('loop', $loop['effect']['type']);
        $this->assertCount(2, $loop['effect']['runs']);
        $this->assertSame([['result' => 'a!'], ['result' => 'b!']], $loop['outputs']['outputs']);
    }

    public function testACallDeeperThanTheDepthLimitFailsTheStep()
    {
        $this->publishCalled('wf-2');
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('call', 'flow', 'sub_process', ['workflowId' => 'wf-2', 'inputs' => ['title' => 'x']]),
        ], [['trigger', 'next', 'call']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD + ['workflowRun' => ['depth' => 5]]);

        $this->assertSame('failed', $run['status']);
        $this->assertFalse($run['refused']);
        $this->assertSame('The called workflow was not started (depth).', $run['error']);
    }

    public function testACallToAWorkflowAlreadyInTheChainFailsTheStepAsARealRunWould()
    {
        $this->publishCalled('wf-2');
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('call', 'flow', 'sub_process', ['workflowId' => 'wf-2', 'inputs' => ['title' => 'x']]),
        ], [['trigger', 'next', 'call']]);

        $chain = ['workflowRun' => ['depth' => 1, 'workflowIds' => ['wf-2']]];
        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD + $chain);

        $this->assertSame('failed', $run['status']);
        $this->assertFalse($run['refused']);
        $this->assertSame('The called workflow was not started (self_trigger).', $run['error']);
    }

    public function testALoopStopsReadingCalledGraphsOnceTheBudgetIsSpent()
    {
        $this->publishCalled('wf-2', ['item', 'index']);
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('loop', 'flow', 'loop_over', ['items' => ['a', 'b', 'c'], 'workflowId' => 'wf-2']),
        ], [['trigger', 'next', 'loop']]);

        $run = $this->dryRun(2)->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('failed', $run['status']);
        $this->assertSame('The dry run took more than 2 steps.', $run['error']);
    }

    public function testANodeOfAClassItCannotHandleIsRefusedAndNothingAfterItRuns()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('tool', 'action', 'call_tool', ['toolId' => 'tool-1']),
            $this->node('status', 'action', 'set_status', ['status' => 'Open']),
        ], [['trigger', 'next', 'tool'], ['tool', 'next', 'status']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('failed', $run['status']);
        $this->assertTrue($run['refused']);
        $this->assertSame('A dry run cannot take a external_write step (call_tool).', $run['error']);
        $this->assertSame(['trigger', 'tool'], $run['path']);
        $this->assertSame([], $this->previews);
    }

    public function testAnUnknownKindIsRefused()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('new', 'action', 'send_rocket'),
        ], [['trigger', 'next', 'new']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertTrue($run['refused']);
        $this->assertSame('A dry run cannot take a action step send_rocket.', $run['error']);
    }

    public function testARefusalInACalledWorkflowRefusesTheWholeDryRun()
    {
        $this->publishCalled('wf-2', ['title'], 'call_tool');
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('call', 'flow', 'sub_process', ['workflowId' => 'wf-2', 'inputs' => ['title' => 'x']]),
        ], [['trigger', 'next', 'call'], ['call', 'failed', 'call']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertTrue($run['refused']);
        $this->assertSame(
            'Called workflow wf-2: A dry run cannot take a external_write step (call_tool).',
            $run['error']
        );
    }

    public function testAFailedStepGoesOnByItsErrorPortAndTheNextStepReadsTheError()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('status', 'action', 'set_status', ['status' => 'Missing']),
            $this->node('note', 'action', 'add_comment', ['body' => 'Failed: {error.message}']),
        ], [['trigger', 'next', 'status'], ['status', 'error', 'note']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['trigger', 'status', 'note'], $run['path']);
        $this->assertSame('failed', $run['steps'][1]['status']);
        $this->assertSame('error', $run['steps'][1]['port']);
        $this->assertSame(['class' => 'non_retryable', 'message' => 'No status Missing.'], $run['steps'][1]['outputs']);
        $this->assertSame(['body' => 'Failed: No status Missing.'], $run['steps'][2]['inputs']);
    }

    public function testATransformStepRunsAndTheLaterStepsReadItsVars()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('name', 'action', 'transform', ['outputs' => [
                'releaseName' => ['expr' => ['concat' => ['Release: ', ['field' => 'issue.subject']]]],
            ]]),
            $this->node('loud', 'action', 'transform', ['outputs' => [
                'releaseName' => ['expr' => ['upper' => [['field' => 'vars.releaseName']]]],
                'status' => ['expr' => ['field' => 'issue.status']],
            ]]),
            $this->node('note', 'action', 'add_comment', ['body' => '{vars.releaseName} ({vars.status})']),
        ], [['trigger', 'next', 'name'], ['name', 'next', 'loud'], ['loud', 'next', 'note']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['trigger', 'name', 'loud', 'note'], $run['path']);
        $this->assertSame(['pure', 'pure', 'pure', 'internal_write'], array_column($run['steps'], 'effectClass'));
        $this->assertSame(['releaseName' => 'Release: Ship it'], $run['steps'][1]['outputs']);
        $this->assertSame('next', $run['steps'][1]['port']);
        $this->assertSame(['releaseName' => 'RELEASE: SHIP IT', 'status' => 'New'], $run['steps'][2]['outputs']);
        $this->assertSame(['body' => 'RELEASE: SHIP IT (New)'], $run['steps'][3]['inputs']);
        $this->assertSame(['releaseName' => 'RELEASE: SHIP IT', 'status' => 'New'], $run['vars']);
    }

    public function testAFailingTransformIsANonRetryableStepErrorWithItsPath()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('name', 'action', 'transform', ['outputs' => ['n' => ['expr' => ['nope' => [1]]]]]),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'name'], ['name', 'next', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('failed', $run['status']);
        $this->assertFalse($run['refused']);
        $this->assertSame('non_retryable', $run['steps'][1]['outputs']['class']);
        $this->assertStringStartsWith('outputs.n.expr.nope: unknown_function:', $run['error']);
        $this->assertSame([], $run['vars']);
    }

    public function testAFailedStepWithoutAnErrorPortFailsTheRun()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('status', 'action', 'set_status', ['status' => 'Missing']),
            $this->node('end', 'action', 'end'),
        ], [['trigger', 'next', 'status'], ['status', 'next', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('failed', $run['status']);
        $this->assertFalse($run['refused']);
        $this->assertSame('No status Missing.', $run['error']);
        $this->assertSame(['trigger', 'status'], $run['path']);
    }

    public function testTheStepBudgetBoundsTheDryRun()
    {
        $this->workflow('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('a', 'action', 'set_status', ['status' => 'Open']),
            $this->node('b', 'action', 'set_status', ['status' => 'Open']),
        ], [['trigger', 'next', 'a'], ['a', 'next', 'b'], ['b', 'next', 'a']]);

        $run = $this->dryRun(5)->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('failed', $run['status']);
        $this->assertSame('The dry run took more than 5 steps.', $run['error']);
        $this->assertCount(5, $run['steps']);
        $this->assertNotEmpty($run['validationErrors']);
    }

    public function testAVersionRunsItsSnapshotNotTheDraft()
    {
        $this->workflow('wf-1', [$this->node('trigger', 'trigger', 'issue.modified')], []);
        $version = $this->versions->publish('wf-1', [
            $this->node('trigger', 'trigger', 'issue.modified'),
            $this->node('end', 'action', 'end'),
        ], [$this->edge(['trigger', 'next', 'end'])]);

        $run = $this->dryRun()->run('wf-1', $version['id'], self::PAYLOAD);

        $this->assertSame(['trigger', 'end'], $run['path']);
        $this->assertSame($version['id'], $run['versionId']);
    }

    public function testAMissingWorkflowVersionOrTriggerOrAProjectOutOfScopeIsRefused()
    {
        $this->workflow('wf-1', [$this->node('trigger', 'trigger', 'issue.modified')], []);
        $dryRun = $this->dryRun();
        $refusals = [];
        foreach ([
            ['wf-9', null, self::PAYLOAD, null],
            ['wf-1', 'v-9', self::PAYLOAD, null],
            ['wf-1', null, self::PAYLOAD, 'nope'],
            ['wf-1', null, ['projectId' => 'project-2'] + self::PAYLOAD, null],
        ] as list($workflowId, $versionId, $payload, $trigger)) {
            try {
                $dryRun->run($workflowId, $versionId, $payload, $trigger);
                $refusals[] = null;
            } catch (DryRunRefusal $e) {
                $refusals[] = $e->getCode();
            }
        }

        $this->assertSame([404, 404, 404, 422], $refusals);
    }

    /**
     * @param  int $maxSteps
     * @return WorkflowDryRun
     */
    private function dryRun($maxSteps = 100)
    {
        $graph = $this->drafts;
        $expressions = new ExpressionResolver();
        $step = new DryRunStep(
            new NodeKindCatalog(),
            $this->actions($expressions),
            $expressions,
            new ConditionEvaluator($expressions),
            new WorkflowTimer($expressions, 30),
            new DryRunCalls(new SubProcessCall($graph, $this->versions, $expressions), $expressions, 10, 5)
        );

        return new WorkflowDryRun($graph, $this->versions, $step, new RuntimeConfig(), $maxSteps);
    }

    /**
     * Publishes a called workflow: a called trigger taking the inputs, then one step, handing back `result`.
     *
     * @param  string   $workflowId
     * @param  string[] $inputs
     * @param  string   $kind       The step's action kind.
     * @return array {id, number}
     */
    private function publishCalled($workflowId, array $inputs = ['title'], $kind = 'add_comment')
    {
        $this->workflow($workflowId, [], [], 'Active');
        $first = $inputs[0];

        return $this->versions->publish($workflowId, [
            $this->node('called', 'trigger', 'called', [
                'inputs' => $inputs,
                'outputs' => ['result' => '{inputs.' . $first . '}!'],
            ]),
            $this->node('comment', 'action', $kind, ['body' => '{inputs.' . $first . '}']),
        ], [$this->edge(['called', 'next', 'comment'])]);
    }

    /**
     * @param  string $id
     * @param  array  $nodes
     * @param  array  $edges
     * @param  string $status
     * @return void
     */
    private function workflow($id, array $nodes, array $edges, $status = 'Draft')
    {
        $this->drafts->put($id, $nodes, $edges, $status);
    }

    /**
     * @param  array $edge [from, port, to]
     * @return array
     */
    private function edge(array $edge)
    {
        return InMemoryWorkflowDrafts::edge($edge);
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
        return InMemoryWorkflowDrafts::node($id, $category, $kind, $config);
    }

    /**
     * Actions whose run fails the test and whose preview reports the resolved settings as the change to issue-1.
     *
     * @param  ExpressionResolver $expressions
     * @return ActionCatalog
     */
    private function actions(ExpressionResolver $expressions)
    {
        $previews = &$this->previews;

        return new class ($expressions, $previews) extends ActionCatalog {
            private $expressions;
            private $previews;

            public function __construct(ExpressionResolver $expressions, array &$previews)
            {
                $this->expressions = $expressions;
                $this->previews = &$previews;
            }

            public function action($kind)
            {
                $expressions = $this->expressions;
                $previews = &$this->previews;

                return new class ($kind, $expressions, $previews) extends WorkflowAction {
                    private $kind;
                    private $resolver;
                    private $previews;

                    public function __construct($kind, ExpressionResolver $resolver, array &$previews)
                    {
                        $this->kind = $kind;
                        $this->resolver = $resolver;
                        $this->previews = &$previews;
                    }

                    public function run(array $config, RunContext $context)
                    {
                        throw new \LogicException('A dry run must not run an action.');
                    }

                    public function preview(array $config, RunContext $context)
                    {
                        if (($config['status'] ?? null) === 'Missing') {
                            throw new WorkflowStepException('No status Missing.');
                        }
                        $this->previews[] = [$this->kind, $config];
                        $fields = [];
                        foreach ($config as $field => $setting) {
                            $before = $context->payload['issue'][$field] ?? null;
                            $fields[$field] = ['before' => $before, 'after' => $this->resolver->resolve($setting, $context->values())];
                        }

                        return ['model' => 'Issue', 'id' => 'issue-1', 'fields' => $fields];
                    }
                };
            }
        };
    }
}
