<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ConditionEvaluator;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\DryRunCalls;
use Gaia\Libraries\Workflows\DryRunConnectorStep;
use Gaia\Libraries\Workflows\DryRunStep;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\SubProcessCall;
use Gaia\Libraries\Workflows\WorkflowDryRun;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Libraries\Workflows\WorkflowTimer;
use Gaia\Tests\Libraries\Integrations\FakeConnector;
use Gaia\Libraries\Integrations\Links\LinkStore;
use Gaia\Libraries\Integrations\Links\OperationLinks;
use PHPUnit\Framework\TestCase;

/**
 * Tests a dry run of connector_action steps (Workflows D-013, D-015): the request is recorded masked and nothing is
 * called, a write goes on by `done` or the chosen outcome or error port, a read goes on with the operation's sample
 * output, and a disabled or missing connection is refused. The fake connector's calls() stays empty throughout.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunConnectorStepTest extends TestCase
{
    private const PAYLOAD = ['eventName' => 'issue.modified', 'projectId' => 'project-1'];
    private const RESOURCE = ['resource' => ['type' => 'Issue', 'id' => 'issue-1']];
    private const LINKS = [
        'c-1:Issue:issue-1:fake.record' => ['remoteId' => 'rec-9', 'remoteKey' => 'REC-9', 'remoteUrl' => null],
    ];

    /**
     * @var InMemoryWorkflowDrafts
     */
    private $drafts;

    /**
     * @var string
     */
    private $status = ConnectionStatus::ACTIVE;

    protected function setUp(): void
    {
        $this->drafts = new class extends InMemoryWorkflowDrafts {
            public function workflow($workflowId)
            {
                $workflow = parent::workflow($workflowId);

                return $workflow === null
                    ? null : $workflow + ['kind' => WorkflowKind::INTEGRATION_FLOW, 'workspaceId' => 'ws-1'];
            }
        };
    }

    public function testAWriteRecordsItsMaskedRequestAndGoesOnByDone()
    {
        $this->flow('create_item', ['name' => 'Item one'], [['call', 'done', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['trigger', 'call', 'end'], $run['path']);
        $step = $run['steps'][1];
        $this->assertSame('done', $step['port']);
        $this->assertSame('external_write', $step['effectClass']);
        $this->assertSame('connector_request', $step['effect']['type']);
        $this->assertSame('c-1', $step['effect']['connectionId']);
        $this->assertSame('fake', $step['effect']['connector']);
        $this->assertSame('create_item', $step['effect']['operation']);
        $request = $step['effect']['request'];
        $this->assertSame('POST', $request['method']);
        $this->assertSame(['name' => 'Item one'], $request['body']);
        $this->assertStringNotContainsString('secret-token', json_encode($step));
    }

    public function testTheResultReportsTheEgressAndTheCostOfTheStep()
    {
        $this->flow('create_item', ['name' => 'Item one'], [['call', 'done', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame(1, count($run['egress']));
        $egress = $run['egress'][0];
        $this->assertSame('call', $egress['stepId']);
        $this->assertSame('c-1', $egress['connectionId']);
        $this->assertSame('create_item', $egress['operation']);
        $this->assertContains(['path' => 'body.name', 'value' => 'Item one'], $egress['fields']);
        $this->assertStringNotContainsString('secret-token', json_encode($run['egress']));
        $cost = $run['steps'][1]['cost'];
        $this->assertSame(1, $cost['externalCalls']);
        $this->assertSame(strlen(json_encode(['name' => 'Item one'])), $cost['payloadBytes']);
        $this->assertSame(0, $cost['dbWrites']);
        $this->assertSame(1, $run['cost']['externalCalls']);
        $this->assertSame($cost['payloadBytes'], $run['cost']['payloadBytes']);
    }

    public function testAWriteGoesOnByTheChosenBusinessOutcome()
    {
        $this->flow('create_item', ['name' => 'a'], [['call', 'done', 'end'], ['call', 'already_exists', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD, null, ['call' => ['port' => 'already_exists', 'outputs' => ['id' => 'x']]]);

        $this->assertSame('already_exists', $run['steps'][1]['port']);
        $this->assertSame(['id' => 'x'], $run['steps'][1]['outputs']);
    }

    public function testAWriteGoesOnByAChosenErrorPort()
    {
        $this->flow('create_item', ['name' => 'a'], [['call', 'done', 'end'], ['call', 'already_exists', 'end'], ['call', 'error:retryable', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD, null, ['call' => 'error:retryable']);

        $this->assertSame('completed', $run['status']);
        $this->assertSame('failed', $run['steps'][1]['status']);
        $this->assertSame('error:retryable', $run['steps'][1]['port']);
    }

    public function testAnErrorPortWithoutAnEdgeFailsTheRun()
    {
        $this->flow('create_item', ['name' => 'a'], [['call', 'done', 'end'], ['call', 'already_exists', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD, null, ['call' => 'error:timeout']);

        $this->assertSame('failed', $run['status']);
        $this->assertFalse($run['refused']);
    }

    public function testAnUnknownOutcomeIsRefused()
    {
        $this->flow('create_item', ['name' => 'a'], [['call', 'done', 'end'], ['call', 'already_exists', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD, null, ['call' => 'nope']);

        $this->assertTrue($run['refused']);
    }

    public function testAReadGoesOnWithTheSampleOutput()
    {
        $this->flow('get_item', ['id' => '7'], [['call', 'done', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertSame(['id' => 'item-sample'], $run['steps'][1]['outputs']);
        $this->assertSame('GET', $run['steps'][1]['effect']['request']['method']);
        $this->assertSame('external_read', $run['steps'][1]['effect']['sideEffect']);
        $this->assertSame(['id' => 'item-sample'], $run['answer']);
    }

    public function testAReadGoesOnWithTheOutputsTheCallerGave()
    {
        $this->flow('get_item', ['id' => '7'], [['call', 'done', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD, null, ['call' => ['port' => 'done', 'outputs' => ['id' => 'mine']]]);

        $this->assertSame(['id' => 'mine'], $run['steps'][1]['outputs']);
    }

    public function testADisabledConnectionIsRefused()
    {
        $this->status = ConnectionStatus::DISABLED;
        $this->flow('create_item', ['name' => 'a'], [['call', 'done', 'end']]);

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertTrue($run['refused']);
        $this->assertSame('The connection Fake is disabled.', $run['error']);
        $this->assertSame(['trigger', 'call'], $run['path']);
    }

    public function testAConnectionOutsideTheWorkspaceIsRefused()
    {
        $this->flow('create_item', ['name' => 'a'], [['call', 'done', 'end']], 'Other');

        $run = $this->dryRun()->run('wf-1', null, self::PAYLOAD);

        $this->assertTrue($run['refused']);
        $this->assertSame("The connection Other is not in the workflow's workspace.", $run['error']);
    }

    /**
     * Links (Integrations D-014): a targets call without a remoteId is previewed with the run's record's link, and the
     * effect shows the link.
     */
    public function testATargetsPreviewUsesTheLinkedRemoteId()
    {
        $this->flow('update_record', ['title' => 'x'], [['call', 'done', 'end']]);

        $run = $this->dryRun(self::LINKS)->run('wf-1', null, self::PAYLOAD + self::RESOURCE);

        $effect = $run['steps'][1]['effect'];
        $this->assertSame('https://fake.example/records/rec-9', $effect['request']['url']);
        $this->assertSame(
            ['role' => 'targets', 'remoteType' => FakeConnector::RECORD, 'remoteId' => 'rec-9', 'remoteKey' => 'REC-9', 'remoteUrl' => null],
            $effect['link']
        );
    }

    /**
     * A creates call shows the link the record already has, which a real run would answer already_linked with.
     */
    public function testACreatesPreviewShowsAnExistingLink()
    {
        $this->flow('create_record', ['title' => 'x'], [['call', 'done', 'end'], ['call', 'already_linked', 'end']]);

        $run = $this->dryRun(self::LINKS)->run('wf-1', null, self::PAYLOAD + self::RESOURCE);

        $this->assertSame(['creates', 'rec-9'], [$run['steps'][1]['effect']['link']['role'], $run['steps'][1]['effect']['link']['remoteId']]);
        $this->assertSame('already_linked', $run['steps'][1]['port']);
    }

    /**
     * A node with linkRecord false reads no link, and a run without a record (or with a blank id) has none: a targets call that declares
     * not_linked goes on by it, as the real call would.
     */
    public function testNoLinkWhenTheNodeSwitchesItOffOrTheRunHasNoRecord()
    {
        $edges = [['call', 'done', 'end'], ['call', 'not_linked', 'end']];
        $this->flow('comment_record', ['body' => 'x'], $edges, 'Fake', ['linkRecord' => false]);
        $off = $this->dryRun(self::LINKS)->run('wf-1', null, self::PAYLOAD + self::RESOURCE);
        $this->flow('comment_record', ['body' => 'x'], $edges);
        $none = $this->dryRun(self::LINKS)->run('wf-1', null, self::PAYLOAD);
        $blank = $this->dryRun(self::LINKS)->run('wf-1', null, self::PAYLOAD + ['resource' => ['type' => 'Issue', 'id' => '  ']]);

        foreach ([$off, $none, $blank] as $run) {
            $this->assertArrayNotHasKey('link', $run['steps'][1]['effect']);
            $this->assertSame('not_linked', $run['steps'][1]['port']);
        }
    }

    /**
     * A targets call with no remoteId and no link, whose operation does not declare not_linked, fails as the real call
     * does.
     */
    public function testATargetsCallWithNoLinkFailsAsTheRealCallDoes()
    {
        $this->flow('update_record', ['title' => 'x'], [['call', 'done', 'end']]);

        $run = $this->dryRun(self::LINKS)->run('wf-1', null, self::PAYLOAD);

        $this->assertSame('failed', $run['steps'][1]['status']);
    }

    /**
     * @param  string   $operation
     * @param  array    $inputs
     * @param  array[]  $edges     [from, port, to]
     * @param  string   $connection
     * @return void
     */
    private function flow($operation, array $inputs, array $edges, $connection = 'Fake', array $settings = [])
    {
        $this->drafts->put('wf-1', [
            InMemoryWorkflowDrafts::node('trigger', 'trigger', 'issue.modified', []),
            InMemoryWorkflowDrafts::node('call', 'action', 'connector_action', [
                'connection' => $connection, 'operation' => $operation, 'inputs' => $inputs,
            ] + $settings),
            InMemoryWorkflowDrafts::node('end', 'action', 'end', []),
        ], array_merge([['trigger', 'next', 'call']], $edges));
    }

    /**
     * @return WorkflowDryRun
     */
    private function dryRun(array $links = [])
    {
        $store = new class ($links) extends LinkStore {
            private $links;

            public function __construct(array $links)
            {
                $this->links = $links;
            }

            public function find(string $connectionId, string $entityType, string $localId, string $remoteType): ?array
            {
                return $this->links["{$connectionId}:{$entityType}:{$localId}:{$remoteType}"] ?? null;
            }
        };
        $status = &$this->status;
        $operations = new class (new ConnectorRegistry([FakeConnector::KEY => [FakeConnector::VERSION => FakeConnector::class]]), $status) extends ConnectorOperations {
            private $status;

            public function __construct(ConnectorRegistry $registry, &$status)
            {
                parent::__construct($registry);
                $this->status = &$status;
            }

            public function connection(?string $workspaceId, string $name): ?array
            {
                return $workspaceId === 'ws-1' && $name === 'Fake'
                    ? ['id' => 'c-1', 'connectorKey' => FakeConnector::KEY, 'connectorVersion' => FakeConnector::VERSION]
                    : null;
            }

            public function openConnection(string $id): ?array
            {
                return ['status' => $this->status, 'connection' => new ConnectorConnection($id, [], ['token' => 'secret-token'])];
            }
        };
        $expressions = new ExpressionResolver();
        $step = new DryRunStep(
            new NodeKindCatalog(),
            new class extends ActionCatalog {
                public function __construct()
                {
                }
            },
            $expressions,
            new ConditionEvaluator($expressions),
            new WorkflowTimer($expressions, 30),
            new DryRunCalls(new SubProcessCall($this->drafts, new InMemoryWorkflowVersions(), $expressions), $expressions, 10, 5),
            null,
            new DryRunConnectorStep($operations, $expressions, new OperationLinks($store))
        );

        return new WorkflowDryRun($this->drafts, new InMemoryWorkflowVersions(), $step, new RuntimeConfig(), 100);
    }
}
