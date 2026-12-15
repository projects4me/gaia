<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ActiveTriggerNodes;
use Gaia\Libraries\Workflows\TriggerMatcher;
use Gaia\Libraries\Workflows\TriggerPayload;
use Gaia\Libraries\Workflows\WorkflowSchedules;
use Gaia\Libraries\Workflows\WorkflowScope;
use PHPUnit\Framework\TestCase;

/**
 * Tests handing events to the workflows they start, the schedules schedule
 * triggers declare, and the payload a workflow starts with. Active trigger
 * nodes are stubbed, so no database is needed.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TriggerDispatchTest extends TestCase
{
    public function testAnEventMatchesTheTriggerNodesWhoseScopeCoversItsProject()
    {
        $matcher = new TriggerMatcher($this->nodes([
            'issue.created' => [
                $this->node('wf-no-scope', []),
                $this->node('wf-project-1', ['project-1']),
                $this->node('wf-projects-1-3', ['project-3', 'project-1']),
                $this->node('wf-project-2', ['project-2']),
            ],
        ]));

        $matches = $matcher->matches('issue.created', 'project-1');

        $this->assertSame(['wf-project-1', 'wf-projects-1-3'], array_column($matches, 'workflowId'));
        $this->assertSame('node-wf-project-1', $matches[0]['nodeId']);
    }

    public function testAnEventNoWorkflowWaitsForMatchesNothing()
    {
        $matcher = new TriggerMatcher($this->nodes([]));

        $this->assertSame([], $matcher->matches('wiki.created', 'project-1'));
    }

    public function testScopeDecodingAndCover()
    {
        $this->assertSame(['p1', 'p2'], WorkflowScope::decode('["p1","p2"]'));
        $this->assertSame([], WorkflowScope::decode(null));
        $this->assertSame([], WorkflowScope::decode('not json'));
        $this->assertFalse(WorkflowScope::covers([], null), 'there are no workflows outside projects');
        $this->assertFalse(WorkflowScope::covers([], 'p1'));
        $this->assertTrue(WorkflowScope::covers(['p1'], 'p1'));
        $this->assertFalse(WorkflowScope::covers(['p1'], null));
        $this->assertFalse(WorkflowScope::covers(['p1'], 'p2'));
    }

    public function testEachScheduleTriggerOfAnActiveWorkflowDeclaresItsSchedule()
    {
        $schedules = new WorkflowSchedules(new RuntimeConfig(), $this->nodes([
            'schedule' => [
                $this->node('wf-weekdays-9', ['project-1'], ['cron' => '0 9 * * 1-5'], 'ws-1'),
                $this->node('wf-berlin', ['project-1'], [
                    'cron' => '*/5 * * * *', 'timezone' => 'Europe/Berlin', 'misfirePolicy' => 'skip',
                ]),
                $this->node('wf-broken', ['project-1'], ['cron' => 'nonsense']),
                $this->node('wf-no-cron', ['project-1'], []),
                $this->node('wf-bad-zone', ['project-1'], ['cron' => '* * * * *', 'timezone' => 'Mars/Olympus']),
            ],
        ]));

        $declared = $schedules->declared();

        $this->assertSame(
            ['workflow:wf-weekdays-9:node-wf-weekdays-9', 'workflow:wf-berlin:node-wf-berlin'],
            array_keys($declared),
            'a node whose settings make no schedule is left out'
        );
        $this->assertSame([
            'ownerId' => 'node-wf-weekdays-9',
            'workspaceId' => 'ws-1',
            'expression' => '0 9 * * 1-5',
            'timezone' => null,
            'misfirePolicy' => null,
            'jobKind' => 'workflow.schedule.start',
            'lane' => 'internal',
            'payload' => ['workflowId' => 'wf-weekdays-9', 'nodeId' => 'node-wf-weekdays-9'],
        ], $declared['workflow:wf-weekdays-9:node-wf-weekdays-9']);
        $berlin = $declared['workflow:wf-berlin:node-wf-berlin'];
        $this->assertSame(['Europe/Berlin', 'skip'], [$berlin['timezone'], $berlin['misfirePolicy']]);
        $this->assertSame('workflownode', $schedules->ownerType());
    }

    public function testAWorkflowDeclaresOnlyItsOwnSchedules()
    {
        $schedules = new WorkflowSchedules(new RuntimeConfig(), $this->nodes([
            'schedule' => [
                $this->node('wf-1', ['project-1'], ['cron' => '0 9 * * *']),
                $this->node('wf-2', ['project-1'], ['cron' => '0 9 * * *']),
            ],
        ]));

        $this->assertSame(['workflow:wf-2:node-wf-2'], array_keys($schedules->declaredFor('wf-2')));
        $this->assertSame([], $schedules->declaredFor('wf-inactive'));
        $this->assertSame('workflow:wf-2:', WorkflowSchedules::prefix('wf-2'));
    }

    public function testARecordPayloadCarriesTheRecordTheChangesAndTheActor()
    {
        $envelope = [
            'eventId' => 'event-1',
            'eventName' => 'issue.assignee.changed',
            'projectId' => 'project-1',
            'actorId' => 'user-1',
            'meta' => ['actorName' => 'Ada'],
        ];
        $payload = (new TriggerPayload())->forRecord($envelope, 'Issue', [
            'id' => 'issue-1',
            'subject' => 'Ship it',
            'assignee' => 'user-2',
            'notAField' => 'x',
        ], [
            'assignee' => ['old' => 'user-3', 'new' => 'user-2'],
            'dateModified' => ['old' => 'a', 'new' => 'b'],
        ]);

        $this->assertSame('event-1', $payload['eventId']);
        $this->assertSame(['id' => 'user-1', 'name' => 'Ada'], $payload['actor']);
        $this->assertSame(['id' => 'issue-1', 'subject' => 'Ship it', 'assignee' => 'user-2'], $payload['issue']);
        $this->assertSame(['assignee' => ['before' => 'user-3', 'after' => 'user-2']], $payload['changes']);
    }

    /**
     * @param  string $workflowId
     * @param  array  $scope
     * @param  array  $config
     * @param  string|null $workspaceId
     * @return array
     */
    private function node($workflowId, array $scope, array $config = [], $workspaceId = null)
    {
        return [
            'workflowId' => $workflowId,
            'nodeId' => 'node-' . $workflowId,
            'config' => $config,
            'scope' => $scope,
            'workspaceId' => $workspaceId,
        ];
    }

    /**
     * @param  array $byKind kind => nodes
     * @return ActiveTriggerNodes
     */
    private function nodes(array $byKind)
    {
        return new class($byKind) extends ActiveTriggerNodes {
            private $byKind;

            public function __construct(array $byKind)
            {
                $this->byKind = $byKind;
            }

            public function ofKind($kind, ?string $workflowId = null, ?string $workspaceId = null)
            {
                $nodes = isset($this->byKind[$kind]) ? $this->byKind[$kind] : [];

                return array_values(array_filter($nodes, function ($node) use ($workflowId) {
                    return $workflowId === null || $node['workflowId'] === $workflowId;
                }));
            }
        };
    }
}
