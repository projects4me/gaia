<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\MVC\Models\Workflow;

/**
 * Checks at publish the workflows a draft's sub-processes call (Workflows D-011): each must exist in the calling
 * workflow's workspace, have a published version that starts with a `called` trigger, and declare as inputs exactly
 * the names the sub-process passes. A loop over items (Workflows D-012) is checked the same way; it passes `item` and
 * `index`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SubProcessTargets
{
    /**
     * @var WorkflowVersionGraph
     */
    private $versions;

    /**
     * @param WorkflowVersionGraph|null $versions The published versions.
     */
    public function __construct(?WorkflowVersionGraph $versions = null)
    {
        $this->versions = $versions ?: new WorkflowVersionGraph();
    }

    /**
     * The problems with the workflows the draft calls, empty when there are none.
     *
     * @param  string  $workflowId The calling workflow.
     * @param  array[] $nodes      Its draft nodes.
     * @return string[]
     */
    public function errors(string $workflowId, array $nodes): array
    {
        $errors = [];
        $caller = null;
        foreach ($nodes as $node) {
            if (!NodeKindCatalog::callsWorkflow($node['category'], $node['kind'])) {
                continue;
            }
            $caller = $caller ?? $this->workspaceOf($workflowId);
            $error = $this->targetError($node, $caller);
            if ($error !== null) {
                $label = NodeKindCatalog::loopsOver($node['category'], $node['kind']) ? 'Loop' : 'Sub-process';
                $errors[] = "{$label} '{$node['name']}' {$error}";
            }
        }

        return $errors;
    }

    /**
     * @param  array       $node
     * @param  array|null  $caller The calling workflow's {workspaceId}.
     * @return string|null
     */
    private function targetError(array $node, $caller)
    {
        $config = is_array($node['config']) ? $node['config'] : [];
        $targetId = isset($config['workflowId']) && is_string($config['workflowId']) ? $config['workflowId'] : '';
        $target = $targetId === '' ? null : $this->workspaceOf($targetId);
        if ($target === null) {
            return 'calls a workflow that does not exist.';
        }
        if ($caller === null || $target['workspaceId'] !== $caller['workspaceId']) {
            return 'calls a workflow of another workspace.';
        }
        $latest = $this->versions->latest($targetId);
        $trigger = $latest === null ? null : $this->trigger((string) $latest['id']);
        if ($trigger === null) {
            return 'calls a workflow whose published version does not start with a called trigger.';
        }
        $declared = SubProcessConfig::names($trigger['config']['inputs'] ?? []);
        // A loop passes every child its item and index (LoopOverConfig::INPUTS).
        $given = NodeKindCatalog::loopsOver($node['category'], $node['kind'])
            ? LoopOverConfig::INPUTS : SubProcessConfig::names($config['inputs'] ?? []);
        if (!SubProcessConfig::inputsMatch($declared, $given)) {
            return 'must pass the inputs the called workflow takes: '
                . ($declared === [] ? 'none' : implode(', ', $declared)) . '.';
        }

        return null;
    }

    /**
     * The version's trigger when it is a called trigger.
     *
     * @param  string $versionId
     * @return array|null
     */
    private function trigger(string $versionId)
    {
        return SubProcessConfig::calledTrigger($this->versions->nodes($versionId));
    }

    /**
     * A live workflow's workspace.
     *
     * @param  string $workflowId
     * @return array|null {workspaceId}; null when there is no such live workflow.
     */
    protected function workspaceOf(string $workflowId): ?array
    {
        $workflow = Workflow::findFirst([
            'columns' => 'workspaceId',
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $workflowId],
        ]);

        return $workflow ? ['workspaceId' => (string) $workflow->workspaceId] : null;
    }
}
