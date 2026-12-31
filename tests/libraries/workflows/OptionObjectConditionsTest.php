<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\ConditionEvaluator;
use Gaia\Libraries\Workflows\ExpressionResolver;
use PHPUnit\Framework\TestCase;

/**
 * A condition compares an option object (a Jira select field: `{self, value, id}`) by its `value` (Workflows D-023).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionObjectConditionsTest extends TestCase
{
    private function values()
    {
        return ['f' => [
            'select' => ['self' => 'https://x/customFieldOption/1', 'value' => 'Prometheus', 'id' => '1'],
            'multi' => [['value' => 'Prometheus'], ['value' => 'Gaia']],
            'noValue' => ['self' => 'x', 'id' => '1'],
            'listValue' => ['value' => ['a']],
            'rank' => ['value' => 7],
            'cleared' => ['self' => 'x', 'value' => ''],
            'other' => ['value' => 'Gaia'],
        ]];
    }

    private function holds($field, $operator, $value)
    {
        $evaluator = new ConditionEvaluator(new ExpressionResolver());
        $condition = ['field' => 'f.' . $field, 'operator' => $operator, 'value' => $value];

        return $evaluator->filter(['conditions' => [$condition]], $this->values()) === 'pass';
    }

    public function testEqualsAndNotEqualsReadTheValue()
    {
        $this->assertTrue($this->holds('select', 'equals', 'Prometheus'));
        $this->assertFalse($this->holds('select', 'equals', 'Gaia'));
        $this->assertFalse($this->holds('select', 'notEquals', 'Prometheus'));
        $this->assertTrue($this->holds('select', 'notEquals', 'Gaia'));
    }

    public function testInAndNotIn()
    {
        $this->assertTrue($this->holds('select', 'in', 'Gaia, Prometheus'));
        $this->assertFalse($this->holds('select', 'notIn', 'Gaia, Prometheus'));
        $this->assertTrue($this->holds('select', 'notIn', 'Gaia'));
    }

    public function testContainsOnAListOfOptionsAndOnTheText()
    {
        $this->assertTrue($this->holds('multi', 'contains', 'Gaia'));
        $this->assertFalse($this->holds('multi', 'contains', 'Hermes'));
        $this->assertTrue($this->holds('select', 'contains', 'rome'));
    }

    public function testGtAndLtReadTheValue()
    {
        $this->assertTrue($this->holds('rank', 'gt', 3));
        $this->assertTrue($this->holds('rank', 'lt', 10));
        $this->assertFalse($this->holds('rank', 'gt', 10));
        $this->assertTrue($this->holds('rank', 'lt', 8));
        $this->assertFalse($this->holds('rank', 'lt', 5));
    }

    public function testAnOptionWithAnEmptyValueIsEmpty()
    {
        $this->assertTrue($this->holds('cleared', 'empty', null));
        $this->assertFalse($this->holds('cleared', 'notEmpty', null));
        $this->assertTrue($this->holds('cleared', 'equals', ''));
        $this->assertFalse($this->holds('cleared', 'lt', 'zzz'));
    }

    public function testTheExpectedSideIsUnwrappedToo()
    {
        $this->assertTrue($this->holds('select', 'equals', ['value' => 'Prometheus']));
        $this->assertFalse($this->holds('select', 'equals', ['value' => 'Gaia']));
        $this->assertTrue($this->holds('select', 'in', [['value' => 'Gaia'], ['value' => 'Prometheus']]));
        $this->assertTrue($this->holds('select', 'notIn', [['value' => 'Gaia']]));
        $this->assertTrue($this->holds('rank', 'gt', ['value' => 3]));
    }

    public function testAnObjectWithoutAScalarValueNeverEquals()
    {
        $this->assertFalse($this->holds('noValue', 'equals', 'x'));
        $this->assertFalse($this->holds('listValue', 'equals', 'a'));
        $this->assertTrue($this->holds('noValue', 'notEmpty', null));
    }
}
