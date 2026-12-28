<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\LoopOverConfig;
use Gaia\Libraries\Workflows\NodeConfigRules;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Tests the node config rules and the references the catalog reads from a
 * config. Row lookups are stubbed, so no database is needed.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class NodeConfigRulesTest extends TestCase
{
    public function testAcceptsAValidConfig()
    {
        $this->assertSame([], $this->rules()->errors('actor', 'run_agent', ['agentId' => 'agent-1', 'prompt' => 'Plan it']));
        $this->assertSame([], $this->rules()->errors('actor', 'ask_user', ['userId' => '{issue.assigneeId}', 'question' => 'OK?']));
        $this->assertSame([], $this->rules()->errors('actor', 'ask_user', ['userId' => 'u', 'question' => 'OK?', 'deadline' => 'PT4H']));
        $this->assertSame(
            ['replied', 'reassigned', 'timeout'],
            (new NodeKindCatalog())->ports('actor', 'ask_user', ['deadline' => 'PT4H'])
        );
        $this->assertSame(['replied', 'reassigned'], (new NodeKindCatalog())->ports('actor', 'ask_user', []));
        $this->assertSame([], $this->rules()->errors('trigger', 'issue.created', []));
        $this->assertSame([], $this->rules()->errors('trigger', 'schedule', ['cron' => '*/5 * * * *']));
        $this->assertSame([], $this->rules()->errors('trigger', 'schedule', [
            'cron' => '0 9 * * 1-5', 'timezone' => 'Europe/Berlin', 'misfirePolicy' => 'fire_all',
        ]));
        $this->assertSame([], $this->rules()->errors('trigger', 'schedule', [
            'cron' => '0 9 * * *', 'timezone' => '', 'misfirePolicy' => '',
        ]), 'empty settings take the defaults');
        $this->assertSame([], $this->rules()->errors('condition', 'filter', [
            'conditions' => [['field' => 'issue.priority', 'operator' => 'equals', 'value' => 'High']],
        ]));
        $this->assertSame([], $this->rules()->errors('condition', 'filter', [
            'conditions' => [
                ['field' => 'issue.priority', 'operator' => 'equals', 'value' => 'High'],
                ['expr' => ['eq' => [['field' => 'issue.status'], 'Done']]],
            ],
        ]), 'an expr condition beside a field condition');
        $this->assertSame([], $this->rules()->errors('condition', 'switch', [
            'cases' => [['key' => 'done', 'conditions' => [['expr' => ['not' => [['field' => 'issue.open']]]]]]],
        ]));
        $this->assertSame([], $this->rules()->errors('timer', 'delay', ['duration' => 'PT15M']));
        $this->assertSame([], $this->rules()->errors('timer', 'delay', ['duration' => 'P30D']), 'the maximum itself');
        $this->assertSame([], $this->rules()->errors('timer', 'wait_until', ['until' => '{issue.endDate}']));
        $this->assertSame(['done'], (new NodeKindCatalog())->ports('timer', 'delay', ['duration' => 'P2D']));
        $this->assertSame([], $this->rules()->errors('action', 'notify', [
            'userId' => 'u', 'message' => 'Hi', 'retry' => ['maxAttempts' => '20', 'backoffBase' => '5', 'backoffMax' => '86400'],
        ]), 'the maxima themselves');
        $this->assertSame([], $this->rules()->errors('flow', 'parallel_split', []));
        $this->assertSame([], $this->rules()->errors('flow', 'join', ['mode' => 'all']));
        $this->assertSame([], $this->rules()->errors('flow', 'join', ['mode' => 'any']));
        $this->assertSame([], $this->rules()->errors('flow', 'join', ['mode' => 'n', 'count' => '2']));
        $this->assertSame([], $this->rules()->errors('flow', 'join', ['mode' => 'n', 'count' => 3]));
        $this->assertSame(['out'], (new NodeKindCatalog())->ports('flow', 'parallel_split', []));
        $this->assertSame(['done'], (new NodeKindCatalog())->ports('flow', 'join', ['mode' => 'all']));
        $this->assertSame('pure', (new NodeKindCatalog())->sideEffectOf('join'));
    }

    /**
     * @dataProvider invalidConfigs
     */
    public function testRejectsAnInvalidConfig($category, $kind, array $config, $message)
    {
        $this->assertContains($message, $this->rules()->errors($category, $kind, $config));
    }

    public static function invalidConfigs()
    {
        $case = function ($key) {
            return ['key' => $key, 'conditions' => [['field' => 'f', 'operator' => 'equals']]];
        };

        return [
            'missing required' => ['actor', 'run_agent', [], 'config.agentId is required for run_agent.'],
            'unknown setting' => ['action', 'end', ['note' => 'x'], 'config.note is not a setting of end.'],
            'missing agent' => ['actor', 'run_agent', ['agentId' => 'gone'], 'config.agentId must name an existing Agent.'],
            'not a string' => ['action', 'set_status', ['status' => ['Open']], 'config.status must be a non-empty string.'],
            'bad operator' => ['condition', 'filter', ['conditions' => [['field' => 'f', 'operator' => 'like']]],
                'config.conditions[0].operator must be one of ' . implode(', ', NodeConfigRules::OPERATORS) . '.'],
            'invalid expr tree' => ['condition', 'filter', ['conditions' => [['expr' => ['and' => [true, ['nope' => []]]]]]],
                'config.conditions[0].expr.and[1].nope: unknown_function: Unknown function "nope"'],
            'expr beside field' => ['condition', 'filter', ['conditions' => [['expr' => true, 'field' => 'f', 'operator' => 'empty']]],
                'config.conditions[0] is an expr condition and holds only expr.'],
            'invalid expr in a case' => ['condition', 'switch', ['cases' => [['key' => 'a', 'conditions' => [['expr' => ['eq' => [1]]]]]]],
                'config.cases[0].conditions[0].expr.eq: arity_mismatch: "eq" takes 2 arguments, not 1'],
            'conditions not a list' => ['condition', 'filter', ['conditions' => ['field' => 'f']],
                'config.conditions must be a non-empty list of conditions.'],
            'duplicate case' => ['condition', 'switch', ['cases' => [$case('a'), $case('a')]],
                "config.cases[1].key must be unique and not 'default'."],
            'default case' => ['condition', 'switch', ['cases' => [$case('default')]],
                "config.cases[0].key must be unique and not 'default'."],
            'bad ask_user deadline' => ['actor', 'ask_user', ['userId' => 'u', 'question' => 'q', 'deadline' => 'soon'],
                'config.deadline must be an ISO-8601 duration such as PT15M or P2D.'],
            'unknown timezone' => ['trigger', 'schedule', ['cron' => '* * * * *', 'timezone' => 'Mars/Olympus'],
                'config.timezone must be an IANA timezone name, such as Europe/Berlin.'],
            'timezone not a string' => ['trigger', 'schedule', ['cron' => '* * * * *', 'timezone' => 1],
                'config.timezone must be an IANA timezone name, such as Europe/Berlin.'],
            'unknown misfire policy' => ['trigger', 'schedule', ['cron' => '* * * * *', 'misfirePolicy' => 'later'],
                'config.misfirePolicy must be one of fire_once, fire_all, skip.'],
            'duration not ISO-8601' => ['timer', 'delay', ['duration' => '15 minutes'],
                'config.duration must be an ISO-8601 duration such as PT15M or P2D.'],
            'duration not a string' => ['timer', 'delay', ['duration' => 900],
                'config.duration must be an ISO-8601 duration such as PT15M or P2D.'],
            'duration of zero' => ['timer', 'delay', ['duration' => 'PT0S'], 'config.duration must be longer than zero.'],
            'duration over the maximum' => ['timer', 'delay', ['duration' => 'P31D'],
                'config.duration must not be longer than 30 days.'],
            'missing until' => ['timer', 'wait_until', [], 'config.until is required for wait_until.'],
            'missing join mode' => ['flow', 'join', [], 'config.mode is required for join.'],
            'unknown join mode' => ['flow', 'join', ['mode' => 'most'], 'config.mode must be one of all, any, n.'],
            'join count not a whole number' => ['flow', 'join', ['mode' => 'n', 'count' => '1.5'],
                'config.count must be a whole number from 1.'],
            'join count of zero' => ['flow', 'join', ['mode' => 'n', 'count' => 0], 'config.count must be a whole number from 1.'],
            'join in mode n without count' => ['flow', 'join', ['mode' => 'n'], 'config.count is required for a join in mode n.'],
            'join count outside mode n' => ['flow', 'join', ['mode' => 'all', 'count' => '2'],
                'config.count is a setting of a join in mode n only.'],
            'retry attempts over the maximum' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => ['maxAttempts' => '21']],
                'config.retry.maxAttempts must be at most 20, the system maximum.'],
            'retry backoff over the maximum' => ['actor', 'ask_user', ['userId' => 'u', 'question' => 'q', 'retry' => ['backoffMax' => '86401']],
                'config.retry.backoffMax must be at most 86400, the system maximum.'],
            'retry attempts of zero' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => ['maxAttempts' => '0']],
                'config.retry.maxAttempts must be a whole number from 1.'],
            'retry base above max' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => ['backoffBase' => '60', 'backoffMax' => '5']],
                'config.retry.backoffBase must not exceed backoffMax.'],
            'retry attempts true' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => ['maxAttempts' => true]],
                'config.retry.maxAttempts must be a whole number from 1.'],
            'retry attempts padded' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => ['maxAttempts' => ' 5']],
                'config.retry.maxAttempts must be a whole number from 1.'],
            'retry unknown setting' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => ['window' => '5']],
                'config.retry.window is not a retry setting; use maxAttempts, backoffBase, backoffMax.'],
            'retry not an object' => ['action', 'notify', ['userId' => 'u', 'message' => 'm', 'retry' => '3'],
                'config.retry must be an object with maxAttempts, backoffBase, backoffMax.'],
            'retry on a node that cannot fail' => ['condition', 'filter', ['conditions' => [['field' => 'a', 'operator' => 'empty']], 'retry' => ['maxAttempts' => '2']],
                'config.retry is not a setting of filter.'],
            'split takes no settings' => ['flow', 'parallel_split', ['mode' => 'all'],
                'config.mode is not a setting of parallel_split.'],
            'sub-process needs a workflow' => ['flow', 'sub_process', [], 'config.workflowId is required for sub_process.'],
            'sub-process of a missing workflow' => ['flow', 'sub_process', ['workflowId' => 'gone'],
                'config.workflowId must name an existing workflow.'],
            'sub-process workflow is no expression' => ['flow', 'sub_process', ['workflowId' => '{issue.id}'],
                'config.workflowId must be the id of a workflow.'],
            'sub-process inputs are a map' => ['flow', 'sub_process', ['workflowId' => 'w', 'inputs' => ['a', 'b']],
                'config.inputs must be an object of name => value.'],
            'sub-process input names' => ['flow', 'sub_process', ['workflowId' => 'w', 'inputs' => ['a b' => 'x']],
                'config.inputs.a b must be a name of letters, digits and _.'],
            'called inputs are a list' => ['trigger', 'called', ['inputs' => ['a' => 'x']],
                'config.inputs must be a list of names.'],
            'called inputs are unique' => ['trigger', 'called', ['inputs' => ['a', 'a']],
                'config.inputs must not name an input twice.'],
            'called outputs are values' => ['trigger', 'called', ['outputs' => ['a' => ['x']]],
                'config.outputs.a must be a value or an expression.'],
            'loop needs items' => ['flow', 'loop_over', ['workflowId' => 'w'],
                'config.items is required for loop_over.'],
            'loop items are an expression' => ['flow', 'loop_over', ['workflowId' => 'w', 'items' => 'a, b'],
                'config.items must be an expression resolving to a list, such as {resource.subtasks}.'],
            'loop needs a workflow' => ['flow', 'loop_over', ['items' => '{resource.subtasks}'],
                'config.workflowId is required for loop_over.'],
            'loop mode' => ['flow', 'loop_over',
                ['workflowId' => 'w', 'items' => '{resource.subtasks}', 'mode' => 'all'],
                'config.mode must be one of sequential, parallel.'],
            'loop maxParallel' => ['flow', 'loop_over',
                ['workflowId' => 'w', 'items' => '{resource.subtasks}', 'maxParallel' => 0],
                'config.maxParallel must be a whole number from 1.'],
        ];
    }

    public function testASubProcessAndACalledTriggerTakeTheirSettings()
    {
        $this->assertSame([], $this->rules()->errors('flow', 'sub_process', [
            'workflowId' => 'w', 'inputs' => ['title' => '{issue.subject}', 'n' => 3],
        ]));
        $this->assertSame([], $this->rules()->errors('trigger', 'called', [
            'inputs' => ['title', 'n'], 'outputs' => ['greeting' => 'Hi {inputs.title}'],
        ]));
        $this->assertSame([], $this->rules()->errors('trigger', 'called', []));
        $catalog = new NodeKindCatalog();
        $this->assertSame(['done', 'failed'], $catalog->ports('flow', 'sub_process', []));
        $this->assertContains('error', $catalog->errorPorts('flow', 'sub_process'));
        $this->assertSame('internal', $catalog->laneOf('sub_process'));
    }

    public function testALoopTakesItsSettings()
    {
        $this->assertSame([], $this->rules()->errors('flow', 'loop_over', [
            'items' => '{resource.subtasks}', 'workflowId' => 'w', 'mode' => 'parallel', 'maxParallel' => 4,
        ]));
        $this->assertSame([], $this->rules()->errors('flow', 'loop_over', [
            'items' => '{resource.subtasks}', 'workflowId' => 'w',
        ]));
        $catalog = new NodeKindCatalog();
        $this->assertSame(['done', 'failed'], $catalog->ports('flow', 'loop_over', []));
        $this->assertContains('error', $catalog->errorPorts('flow', 'loop_over'));
        $this->assertSame('internal', $catalog->laneOf('loop_over'));
    }

    public function testALoopKeepsItsBoundOfChildRunsInFlight()
    {
        $this->assertSame(1, LoopOverConfig::inFlight(['maxParallel' => 5], 10));
        $this->assertSame(5, LoopOverConfig::inFlight(['mode' => 'parallel', 'maxParallel' => 5], 10));
        $this->assertSame(10, LoopOverConfig::inFlight(['mode' => 'parallel', 'maxParallel' => 50], 10));
        $this->assertSame(10, LoopOverConfig::inFlight(['mode' => 'parallel'], 10));
    }

    public function testTheLoopLimitsAreConfiguredAndCapped()
    {
        $defaults = new RuntimeConfig();
        $this->assertSame(1000, $defaults->loopMaxItems());
        $this->assertSame(10, $defaults->loopMaxParallel());
        $set = new RuntimeConfig(['loops' => ['maxItems' => 50000, 'maxParallel' => 3]]);
        $this->assertSame(10000, $set->loopMaxItems());
        $this->assertSame(3, $set->loopMaxParallel());
    }

    /**
     * A connector_action takes linkRecord as true or false (Integrations D-014).
     */
    public function testAConnectorActionTakesLinkRecordAsABoolean()
    {
        $config = ['connection' => 'Fake', 'operation' => 'create_record'];

        $this->assertSame([], $this->rules()->errors('action', 'connector_action', $config + ['linkRecord' => false]));
        $this->assertSame([], $this->rules()->errors('action', 'connector_action', $config + ['linkRecord' => true]));
        $this->assertSame(
            ['config.linkRecord must be true or false.'],
            $this->rules()->errors('action', 'connector_action', $config + ['linkRecord' => 'no'])
        );
    }

    public function testReferencesLeaveOutExpressions()
    {
        $catalog = new NodeKindCatalog();

        $this->assertSame(
            [['entityType' => 'Agent', 'entityId' => 'agent-1']],
            $catalog->references('actor', 'run_agent', ['agentId' => 'agent-1'])
        );
        $this->assertSame([], $catalog->references('action', 'assign', ['assigneeId' => '{issue.assigneeId}']));
        $this->assertSame(
            [['entityType' => 'User', 'entityId' => 'user-1']],
            $catalog->references('action', 'notify', ['userId' => 'user-1', 'message' => 'Done'])
        );
    }

    private function rules()
    {
        return new class () extends NodeConfigRules {
            protected function exists($model, $id)
            {
                return $id !== 'gone';
            }

            protected function timerMaxDays()
            {
                return 30;
            }

            protected function runtimeConfig()
            {
                return new RuntimeConfig();
            }
        };
    }
}
