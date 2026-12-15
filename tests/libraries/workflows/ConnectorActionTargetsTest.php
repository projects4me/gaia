<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Workflows\ConnectorAction;
use Gaia\Libraries\Workflows\ConnectorActionTargets;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\OperationInputs;
use Gaia\Libraries\Workflows\WorkflowGraph;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Tests\Libraries\Integrations\FakeConnector;
use PHPUnit\Framework\TestCase;

/**
 * Tests the publish checks of connector_action nodes (Workflows D-015): only an integration flow may use the kind, the
 * connection is one of the workflow's workspace, the operation exists, the inputs match its schema, and the business
 * outcome ports are the operation's and all connected. Also the graph's side: an edge from an outcome-named port of a
 * connector action is accepted, and from any other node it is not. The fake connector's create_item takes `name`
 * (required) and declares `already_exists`.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorActionTargetsTest extends TestCase
{
    public function testAValidActionInAnIntegrationFlowHasNoErrors()
    {
        $this->assertSame([], $this->errors(WorkflowKind::INTEGRATION_FLOW, ['name' => '{issue.subject}']));
    }

    public function testABusinessWorkflowCannotUseTheKind()
    {
        $this->assertSame([ConnectorAction::BUSINESS_REFUSAL], $this->errors(WorkflowKind::BUSINESS, ['name' => 'a']));
    }

    public function testAConnectionOutsideTheWorkspaceIsRefused()
    {
        $this->assertSame(
            ["Connector action 'call' names the connection Other, which is not in the workflow's workspace."],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, ['name' => 'a'], 'Other')
        );
    }

    public function testAnUnknownOperationIsRefused()
    {
        $this->assertSame(
            ["Connector action 'call' names the operation delete_item, which the connection Fake does not have."],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, ['name' => 'a'], 'Fake', 'delete_item')
        );
    }

    public function testInputsThatDoNotMatchTheSchemaAreRefused()
    {
        $this->assertSame(
            [
                "Connector action 'call' needs the input name.",
                "Connector action 'call' has no input colour; it takes name.",
            ],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, ['colour' => 'red'])
        );
        $this->assertSame(
            ["Connector action 'call' takes a string as the input name."],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, ['name' => 5])
        );
    }

    public function testEveryDeclaredOutcomeMustBeConnectedAndNoOther()
    {
        $this->assertSame(
            [
                "Connector action 'call' has an edge from 'gone', which is not an outcome of create_item"
                . ' (already_exists).',
                "Connector action 'call' does not connect the outcome 'already_exists' of create_item; connect it or"
                . ' end it with an end node.',
            ],
            $this->errors(WorkflowKind::INTEGRATION_FLOW, ['name' => 'a'], 'Fake', 'create_item', 'gone')
        );
    }

    public function testAnArrayOrObjectInputTakesAnExpression()
    {
        $schema = ['properties' => ['tags' => ['type' => 'array'], 'labels' => ['type' => 'array']]];

        $this->assertSame(
            ['takes an expression for the array input tags; a config value holds only a scalar.'],
            OperationInputs::errors($schema, ['tags' => 'a', 'labels' => '{trigger.labels}'])
        );
    }

    public function testTheGraphAcceptsAnOutcomePortOnlyOnAConnectorAction()
    {
        $nodes = [
            ['id' => 'call', 'name' => 'call', 'category' => 'action', 'kind' => ConnectorAction::KIND, 'config' => []],
            ['id' => 'note', 'name' => 'note', 'category' => 'action', 'kind' => 'add_comment', 'config' => []],
            ['id' => 'end', 'name' => 'end', 'category' => 'action', 'kind' => 'end', 'config' => []],
        ];
        $graph = new WorkflowGraph();
        $edge = function (string $from, string $port) {
            return ['id' => 'e', 'fromNodeId' => $from, 'fromPort' => $port, 'toNodeId' => 'end'];
        };

        $this->assertSame([], $graph->edgeErrors($nodes, [], $edge('call', 'already_exists')));
        $this->assertSame([], $graph->edgeErrors($nodes, [], $edge('call', 'error:timeout')));
        $this->assertNotSame([], $graph->edgeErrors($nodes, [], $edge('call', 'Not An Outcome')));
        $this->assertNotSame([], $graph->edgeErrors($nodes, [], $edge('note', 'already_exists')));
    }

    /**
     * The errors of a draft: trigger → call (done → end, already_exists or the given port → end).
     *
     * @param string $kind       The workflow's kind
     * @param array  $inputs
     * @param string $connection The connection the node names; `Fake` is the workspace's
     * @param string $operation
     * @param string $outcome    The outcome port connected
     * @return string[]
     */
    private function errors(
        string $kind,
        array $inputs,
        string $connection = 'Fake',
        string $operation = 'create_item',
        string $outcome = 'already_exists'
    ): array {
        $nodes = [
            ['id' => 'trigger', 'name' => 'trigger', 'category' => 'trigger', 'kind' => 'issue.created', 'config' => []],
            [
                'id' => 'call',
                'name' => 'call',
                'category' => 'action',
                'kind' => ConnectorAction::KIND,
                'config' => ['connection' => $connection, 'operation' => $operation, 'inputs' => $inputs],
            ],
            ['id' => 'end', 'name' => 'end', 'category' => 'action', 'kind' => 'end', 'config' => []],
        ];
        $edges = [
            ['fromNodeId' => 'trigger', 'fromPort' => 'next', 'toNodeId' => 'call'],
            ['fromNodeId' => 'call', 'fromPort' => 'done', 'toNodeId' => 'end'],
            ['fromNodeId' => 'call', 'fromPort' => 'error:timeout', 'toNodeId' => 'end'],
            ['fromNodeId' => 'call', 'fromPort' => $outcome, 'toNodeId' => 'end'],
        ];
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

        return (new ConnectorActionTargets($operations, $graph))->errors('wf-1', $nodes, $edges);
    }
}
