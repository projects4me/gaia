<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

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
        $this->assertSame([], $this->rules()->errors('timer', 'delay', ['duration' => 'PT15M']));
        $this->assertSame([], $this->rules()->errors('timer', 'delay', ['duration' => 'P30D']), 'the maximum itself');
        $this->assertSame([], $this->rules()->errors('timer', 'wait_until', ['until' => '{issue.endDate}']));
        $this->assertSame(['done'], (new NodeKindCatalog())->ports('timer', 'delay', ['duration' => 'P2D']));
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
            'split takes no settings' => ['flow', 'parallel_split', ['mode' => 'all'],
                'config.mode is not a setting of parallel_split.'],
        ];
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
        };
    }
}
