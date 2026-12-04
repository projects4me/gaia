<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Meta;

use Gaia\Libraries\Meta\ServiceRules;
use PHPUnit\Framework\TestCase;

/**
 * A model's `acl.service` is one rule or a list of rules, one per service kind (D-078).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceRulesTest extends TestCase
{
    public function testTheSingleRuleFormIsAListOfThatRule()
    {
        $rule = ['actions' => ['get'], 'kinds' => ['runtime'], 'filter' => 'Widget.shared = 1'];

        $this->assertSame([$rule], ServiceRules::of($rule));
        $this->assertSame($rule, ServiceRules::forKind($rule, 'runtime'));
        $this->assertSame([], ServiceRules::forKind($rule, 'hermes'));
    }

    public function testNothingDeclaredIsNoRule()
    {
        foreach ([null, [], 'get', 7] as $service) {
            $this->assertSame([], ServiceRules::of($service));
            $this->assertSame([], ServiceRules::forKind($service, 'runtime'));
        }
    }

    public function testAListAnswersEachKindByItsRule()
    {
        $runtime = ['actions' => ['get'], 'kinds' => ['runtime'], 'filter' => 'Widget.bound = 1'];
        $readers = ['actions' => ['get'], 'kinds' => ['mnemosyne', 'hermes'], 'filter' => 'Widget.deleted = 0'];

        $this->assertSame([$runtime, $readers], ServiceRules::of([$runtime, 'junk', $readers]));
        $this->assertSame($runtime, ServiceRules::forKind([$runtime, $readers], 'runtime'));
        $this->assertSame($readers, ServiceRules::forKind([$runtime, $readers], 'mnemosyne'));
        $this->assertSame($readers, ServiceRules::forKind([$runtime, $readers], 'hermes'));
        $this->assertSame([], ServiceRules::forKind([$runtime, $readers], 'ares'));
    }

    public function testRulesReadFromConfigObjects()
    {
        $rule = new class {
            public function toArray()
            {
                return ['actions' => ['get'], 'kinds' => ['runtime']];
            }
        };

        $this->assertSame([['actions' => ['get'], 'kinds' => ['runtime']]], ServiceRules::of([$rule]));
    }

    public function testDistinctKindsAreAccepted()
    {
        $metadata = ['acl' => ['service' => [
            ['actions' => ['get'], 'kinds' => ['runtime', 'runtime']],
            ['actions' => ['get'], 'kinds' => ['mnemosyne']],
        ]]];

        $this->assertSame($metadata, ServiceRules::apply('Widget', $metadata));
        $this->assertSame([], ServiceRules::apply('Widget', []));
    }

    public function testAKindInTwoRulesFailsAtLoad()
    {
        $metadata = ['acl' => ['service' => [
            ['actions' => ['get'], 'kinds' => ['runtime'], 'filter' => 'Widget.bound = 1'],
            ['actions' => ['get'], 'kinds' => ['mnemosyne', 'runtime']],
        ]]];

        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage(
            "Model Widget names service kind 'runtime' in more than one acl.service rule; a kind takes one rule."
        );

        ServiceRules::apply('Widget', $metadata);
    }

    public function testAnUnknownKindHasNoRule()
    {
        $this->assertSame([], ServiceRules::forKind(['actions' => ['get'], 'kinds' => ['runtime']], 'hermes'));
    }

    public function testAKindRepeatedInOneRuleIsAccepted()
    {
        $metadata = ['acl' => ['service' => ['actions' => ['get'], 'kinds' => ['runtime', 'runtime']]]];

        $this->assertSame($metadata, ServiceRules::apply('Widget', $metadata));
    }

    /**
     * @return array[]
     */
    public static function malformedServices()
    {
        $rules = 'each rule must name its kinds as a non-empty list of strings';

        return [
            'string' => ['runtime', 'it must be a rule or a non-empty list of rules'],
            'true' => [true, 'it must be a rule or a non-empty list of rules'],
            'empty list' => [[], 'it must be a rule or a non-empty list of rules'],
            'actions as the rule' => [['get', 'update'], 'each item of the list must be a rule'],
            'string in the list' => [[['actions' => ['get'], 'kinds' => ['runtime']], 'hermes'],
                'each item of the list must be a rule'],
            'no kinds' => [['actions' => ['get']], $rules],
            'kinds as a string' => [['actions' => ['get'], 'kinds' => 'runtime'], $rules],
            'empty kinds' => [['actions' => ['get'], 'kinds' => []], $rules],
            'non-string kind' => [[['actions' => ['get'], 'kinds' => ['runtime', 7]]], $rules],
        ];
    }

    /**
     * @dataProvider malformedServices
     * @param mixed $service
     * @param string $problem
     */
    public function testAMalformedServiceFailsAtLoad($service, $problem)
    {
        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage("Model Widget has an invalid acl.service: {$problem}.");

        ServiceRules::apply('Widget', ['acl' => ['service' => $service]]);
    }
}
