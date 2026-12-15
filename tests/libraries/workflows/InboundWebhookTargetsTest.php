<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\InboundWebhookTargets;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Tests\Libraries\Integrations\FakeConnector;
use PHPUnit\Framework\TestCase;

/**
 * The publish checks of an inbound_webhook trigger (Workflows D-016): integration flows only, a live connection of
 * the workflow's workspace and an event type its connector declares.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InboundWebhookTargetsTest extends TestCase
{
    /**
     * @return void
     */
    public function testAValidTriggerInAnIntegrationFlowHasNoErrors()
    {
        $this->assertSame([], $this->errors(WorkflowKind::INTEGRATION_FLOW));
    }

    /**
     * @return void
     */
    public function testABusinessWorkflowCannotUseTheKind()
    {
        $this->assertSame([InboundWebhookTargets::BUSINESS_REFUSAL], $this->errors(WorkflowKind::BUSINESS));
    }

    /**
     * @return void
     */
    public function testAConnectionOutsideTheWorkspaceIsRefused()
    {
        $this->assertSame(
            ["Inbound webhook trigger 'hook' names the connection Other, which is not in the workflow's workspace."],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, 'Other')
        );
    }

    /**
     * @return void
     */
    public function testAnEventTypeTheConnectorDoesNotDeclareIsRefused()
    {
        $this->assertSame(
            ["Inbound webhook trigger 'hook' names the event type item.renamed, which the connection Fake does not declare."],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, 'Fake', 'item.renamed')
        );
    }

    /**
     * @return void
     */
    public function testAWorkflowWithoutTheTriggerIsNotChecked()
    {
        $nodes = [['id' => 't', 'name' => 't', 'category' => 'trigger', 'kind' => 'issue.created', 'config' => []]];

        $this->assertSame([], $this->targets(WorkflowKind::BUSINESS)->errors('wf-1', $nodes));
    }

    /**
     * Only an integration flow may hold the kind, and its config names the connection and the event type.
     *
     * @return void
     */
    public function testTheCatalogDescribesTheKind()
    {
        $catalog = new NodeKindCatalog();

        $this->assertTrue($catalog->has(NodeKindCatalog::TRIGGER, NodeKindCatalog::INBOUND_WEBHOOK));
        $this->assertTrue(NodeKindCatalog::integrationOnly(NodeKindCatalog::TRIGGER, NodeKindCatalog::INBOUND_WEBHOOK));
        $this->assertFalse(NodeKindCatalog::integrationOnly(NodeKindCatalog::TRIGGER, 'issue.created'));
        $this->assertSame(
            ['connection' => ['type' => 'string', 'required' => true], 'eventType' => ['type' => 'string', 'required' => true]],
            $catalog->configFields(NodeKindCatalog::TRIGGER, NodeKindCatalog::INBOUND_WEBHOOK)
        );
        $this->assertSame(['next'], $catalog->ports(NodeKindCatalog::TRIGGER, NodeKindCatalog::INBOUND_WEBHOOK, []));
    }

    /**
     * @param  string $kind
     * @param  string $connection
     * @param  string $eventType
     * @return string[]
     */
    private function errors(string $kind, string $connection = 'Fake', string $eventType = 'item.created'): array
    {
        $nodes = [
            [
                'id' => 'hook',
                'name' => 'hook',
                'category' => NodeKindCatalog::TRIGGER,
                'kind' => NodeKindCatalog::INBOUND_WEBHOOK,
                'config' => ['connection' => $connection, 'eventType' => $eventType],
            ],
            ['id' => 'end', 'name' => 'end', 'category' => 'action', 'kind' => 'end', 'config' => []],
        ];

        return $this->targets($kind)->errors('wf-1', $nodes);
    }

    /**
     * @param  string $kind
     * @return InboundWebhookTargets
     */
    private function targets(string $kind): InboundWebhookTargets
    {
        $operations = new class (
            new ConnectorRegistry([FakeConnector::KEY => [FakeConnector::VERSION => FakeConnector::class]])
        ) extends ConnectorOperations {
            public function connection(?string $workspaceId, string $name): ?array
            {
                return $workspaceId === 'ws-1' && $name === 'Fake'
                    ? ['id' => 'c-1', 'connectorKey' => FakeConnector::KEY, 'connectorVersion' => FakeConnector::VERSION]
                    : null;
            }
        };
        $graph = new class ($kind) extends WorkflowGraphReader {
            private $kind;

            public function __construct(string $kind)
            {
                $this->kind = $kind;
            }

            public function workflow($workflowId)
            {
                return ['id' => $workflowId, 'kind' => $this->kind, 'workspaceId' => 'ws-1'];
            }
        };

        return new InboundWebhookTargets($operations, $graph);
    }
}
