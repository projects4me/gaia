<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Checks a draft's connector_action nodes at publish (Workflows D-015):
 * - only an integration flow may use the kind (a business workflow is refused, whatever else it has);
 * - the connection is a live connection of that name in the workflow's workspace;
 * - the operation is one the connection's connector version has;
 * - the inputs match the operation's input schema (OperationInputs);
 * - each edge from a business outcome port names an outcome the operation declares, and each declared outcome is
 *   connected, as every other port of a node must be.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorActionTargets
{
    /**
     * @var ConnectorOperations
     */
    private $operations;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @param ConnectorOperations|null $operations
     * @param WorkflowGraphReader|null $graph Reads the workflow's kind and workspace
     */
    public function __construct(?ConnectorOperations $operations = null, ?WorkflowGraphReader $graph = null)
    {
        $this->operations = $operations ?: new ConnectorOperations();
        $this->graph = $graph ?: new WorkflowGraphReader();
    }

    /**
     * The problems with the draft's connector_action nodes, empty when there are none.
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @param  array[] $edges fromNodeId, fromPort, toNodeId
     * @return string[]
     */
    public function errors(string $workflowId, array $nodes, array $edges): array
    {
        $actions = array_values(array_filter($nodes, function (array $node) {
            return NodeKindCatalog::hasOutcomePorts($node['category'], $node['kind']);
        }));
        if ($actions === []) {
            return [];
        }
        $workflow = $this->graph->workflow($workflowId);
        if ($workflow === null || !WorkflowKind::isIntegrationFlow($workflow['kind'] ?? null)) {
            return [ConnectorAction::BUSINESS_REFUSAL];
        }
        $errors = [];
        foreach ($actions as $node) {
            foreach ($this->nodeErrors($node, $workflow['workspaceId'] ?? null, $edges) as $error) {
                $errors[] = "Connector action '{$node['name']}' {$error}";
            }
        }

        return $errors;
    }

    /**
     * @param  array       $node
     * @param  string|null $workspaceId
     * @param  array[]     $edges
     * @return string[]
     */
    private function nodeErrors(array $node, ?string $workspaceId, array $edges): array
    {
        $config = is_array($node['config']) ? $node['config'] : [];
        $name = (string) ($config['connection'] ?? '');
        $connection = $this->operations->connection($workspaceId, $name);
        if ($connection === null) {
            return ["names the connection {$name}, which is not in the workflow's workspace."];
        }
        $operationName = (string) ($config['operation'] ?? '');
        $operation = $this->operations->operation($connection, $operationName);
        if ($operation === null) {
            return ["names the operation {$operationName}, which the connection {$name} does not have."];
        }
        $inputs = isset($config['inputs']) && is_array($config['inputs']) ? $config['inputs'] : [];
        $errors = OperationInputs::errors($operation->inputSchema(), $inputs);

        $declared = $operation->businessOutcomes();
        $fixed = array_merge(
            [ConnectorAction::DONE, CompensationPaths::PORT],
            ErrorPorts::all()
        );
        foreach (array_intersect($declared, $fixed) as $outcome) {
            $errors[] = "uses {$operationName}, whose outcome '{$outcome}' clashes with the port of the same name.";
        }
        $connected = [];
        foreach ($edges as $edge) {
            if ($edge['fromNodeId'] !== $node['id'] || in_array($edge['fromPort'], $fixed, true)) {
                continue;
            }
            $connected[] = $edge['fromPort'];
            if (!in_array($edge['fromPort'], $declared, true)) {
                $errors[] = "has an edge from '{$edge['fromPort']}', which is not an outcome of {$operationName}"
                    . ($declared === [] ? '; it declares none.' : ' (' . implode(', ', $declared) . ').');
            }
        }
        foreach (array_diff($declared, $connected, $fixed) as $outcome) {
            $errors[] = "does not connect the outcome '{$outcome}' of {$operationName}; connect it or end it with an"
                . ' end node.';
        }

        return $errors;
    }
}
