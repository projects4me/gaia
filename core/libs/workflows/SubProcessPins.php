<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The versions a run's sub-processes and loops call (Workflows D-011, D-012): for each workflow a sub-process or loop
 * node of the run's version names, the latest version of that workflow when it is Active, as the run starts. They are recorded on the
 * run (`Workflowrun.pins`), so publishing a new version of a called workflow does not change a run in flight.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SubProcessPins
{
    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var WorkflowVersionGraph
     */
    private $versions;

    /**
     * @param WorkflowGraphReader|null  $graph    Reads the called workflows' status.
     * @param WorkflowVersionGraph|null $versions The published versions.
     */
    public function __construct(?WorkflowGraphReader $graph = null, ?WorkflowVersionGraph $versions = null)
    {
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->versions = $versions ?: new WorkflowVersionGraph();
    }

    /**
     * The pins of a run of the version.
     *
     * @param  string $versionId The version the run is pinned to.
     * @return array workflowId => {id, number}; empty when the version calls no sub-process.
     */
    public function of($versionId)
    {
        return $this->forNodes($this->versions->nodes((string) $versionId));
    }

    /**
     * The pins of a run of a graph with these nodes: the latest version of each Active workflow a node calls. A dry
     * run of a draft pins its calls this way (WorkflowDryRun).
     *
     * @param  array[] $nodes
     * @return array workflowId => {id, number}
     */
    public function forNodes(array $nodes)
    {
        $pins = [];
        foreach ($nodes as $node) {
            if (!NodeKindCatalog::callsWorkflow($node['category'], $node['kind'])) {
                continue;
            }
            $workflowId = isset($node['config']['workflowId']) ? (string) $node['config']['workflowId'] : '';
            if ($workflowId === '' || isset($pins[$workflowId])) {
                continue;
            }
            $workflow = $this->graph->workflow($workflowId);
            $latest = $workflow !== null && $workflow['status'] === WorkflowStatus::ACTIVE
                ? $this->versions->latest($workflowId) : null;
            if ($latest !== null) {
                $pins[$workflowId] = ['id' => (string) $latest['id'], 'number' => (int) $latest['number']];
            }
        }

        return $pins;
    }

    /**
     * The pins stored on a run.
     *
     * @param  mixed $value The `pins` column.
     * @return array workflowId => {id, number}
     */
    public static function decode($value)
    {
        $pins = is_string($value) ? json_decode($value, true) : $value;

        return is_array($pins) ? $pins : [];
    }
}
