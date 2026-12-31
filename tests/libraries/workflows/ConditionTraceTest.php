<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\ConditionEvaluator;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\WorkflowStep;
use PHPUnit\Framework\TestCase;

/**
 * Switch and Filter steps record what each condition compared and the port they took.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConditionTraceTest extends TestCase
{
    private function payload($team)
    {
        return ['event' => ['issue' => ['fields' => ['customfield_10044' => ['id' => '1', 'value' => $team]]]]];
    }

    private function switchNode()
    {
        return ['id' => 'n1', 'category' => 'condition', 'kind' => 'switch', 'config' => ['cases' => [[
            'key' => 'prom', 'label' => 'Prometheus',
            'conditions' => [[
                'field' => 'event.issue.fields.customfield_10044.value', 'operator' => 'equals', 'value' => 'Prometheus',
            ]],
        ]]]];
    }

    private function take(array $node, array $payload)
    {
        $context = new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Triage', 'version' => 1], 'user-1', $payload);

        return (new WorkflowStep())->take($node, $context, 1);
    }

    public function testASwitchTakingDefaultRecordsWhatItCompared()
    {
        $step = $this->take($this->switchNode(), $this->payload('Gaia'));

        $this->assertSame('default', $step['port']);
        $this->assertSame('default', $step['outputs']['port']);
        $case = $step['outputs']['cases'][0];
        $this->assertSame('prom', $case['port']);
        $this->assertSame('Prometheus', $case['label']);
        $this->assertFalse($case['matched']);
        $this->assertSame('Gaia', $case['conditions'][0]['actual']);
        $this->assertSame('Prometheus', $case['conditions'][0]['expected']);
        $this->assertSame('equals', $case['conditions'][0]['operator']);
        $this->assertFalse($case['conditions'][0]['held']);
    }

    public function testASwitchStopsListingCasesAtTheFirstMatch()
    {
        $node = $this->switchNode();
        $node['config']['cases'][] = ['key' => 'other', 'conditions' => [['field' => 'x', 'operator' => 'empty']]];
        $step = $this->take($node, $this->payload('Prometheus'));

        $this->assertSame('prom', $step['port']);
        $this->assertCount(1, $step['outputs']['cases']);
        $this->assertTrue($step['outputs']['cases'][0]['matched']);
    }

    public function testAFilterShowsPassed()
    {
        $node = ['id' => 'n2', 'category' => 'condition', 'kind' => 'filter', 'config' => ['conditions' => [[
            'field' => 'event.issue.fields.customfield_10044.value', 'operator' => 'equals', 'value' => 'Gaia',
        ]]]];
        $step = $this->take($node, $this->payload('Gaia'));

        $this->assertSame('pass', $step['port']);
        $this->assertTrue($step['outputs']['passed']);
        $this->assertSame('pass', $step['outputs']['port']);
        $this->assertTrue($step['outputs']['conditions'][0]['held']);
    }

    public function testLongTextIsCut()
    {
        $evaluator = new ConditionEvaluator(new ExpressionResolver());
        list(, $out) = $evaluator->traceFilter(['conditions' => [
            ['field' => 'a', 'operator' => 'equals', 'value' => 'x'],
        ]], ['a' => str_repeat('y', 1500)]);

        $this->assertSame(1001, mb_strlen($out['conditions'][0]['actual']));
        $this->assertSame('…', mb_substr($out['conditions'][0]['actual'], -1));
    }
}
