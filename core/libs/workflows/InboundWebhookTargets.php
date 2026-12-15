<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Checks a draft's inbound_webhook triggers at publish (Workflows D-016):
 * - only an integration flow may use the kind (a business workflow is refused, whatever else it has);
 * - the connection is a live connection of that name in the workflow's workspace;
 * - the event type is one the connection's connector version declares (Connector::triggers()).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InboundWebhookTargets
{
    /**
     * The refusal of the kind in a business workflow, on the node's save and at publish.
     */
    public const BUSINESS_REFUSAL = 'Only an integration flow can use an inbound_webhook trigger.';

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
     * The problems with the draft's inbound_webhook triggers, empty when there are none.
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    public function errors(string $workflowId, array $nodes): array
    {
        $triggers = array_values(array_filter($nodes, function (array $node) {
            return $node['category'] === NodeKindCatalog::TRIGGER && $node['kind'] === NodeKindCatalog::INBOUND_WEBHOOK;
        }));
        if ($triggers === []) {
            return [];
        }
        $workflow = $this->graph->workflow($workflowId);
        if ($workflow === null || !WorkflowKind::isIntegrationFlow($workflow['kind'] ?? null)) {
            return [self::BUSINESS_REFUSAL];
        }
        $errors = [];
        foreach ($triggers as $node) {
            $error = $this->nodeError($node, $workflow['workspaceId'] ?? null);
            if ($error !== null) {
                $errors[] = "Inbound webhook trigger '{$node['name']}' {$error}";
            }
        }

        return $errors;
    }

    /**
     * @param  array       $node
     * @param  string|null $workspaceId
     * @return string|null
     */
    private function nodeError(array $node, ?string $workspaceId): ?string
    {
        $config = is_array($node['config']) ? $node['config'] : [];
        $name = is_string($config['connection'] ?? null) ? $config['connection'] : '';
        $connection = $this->operations->connection($workspaceId, $name);
        if ($connection === null) {
            return "names the connection {$name}, which is not in the workflow's workspace.";
        }
        $eventType = is_string($config['eventType'] ?? null) ? $config['eventType'] : '';
        if ($this->operations->trigger($connection, $eventType) === null) {
            return "names the event type {$eventType}, which the connection {$name} does not declare.";
        }

        return null;
    }
}
