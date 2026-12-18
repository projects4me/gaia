<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Replays an ended run with the same input (Workflows D-020): a new run of the workflow from the original's trigger
 * node, event name, record and inputs, on the workflow's current published version, launched like a run an event
 * starts (RunLauncher) and linked to the original by `replayOfRunId`. The replay stays in the original's chain at its
 * depth, so the chain's budget (ChainBudget) and the workflow's budget (WorkflowBudget) apply to it as to any start.
 * It has an event id of its own, so the once-per-event rule (EventRuns) does not hold it back.
 *
 * It is refused when the original is still open, a sub-process called it (its caller is replayed instead), the
 * workflow is not Active or has no published version, the original's trigger node is not in the current version or
 * is of another kind now, or the original's project is no longer in the workflow's scope.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunReplay
{
    /**
     * The statuses of a run that has not ended.
     */
    private const OPEN = [RunStatus::RUNNING, RunStatus::WAITING, RunStatus::COMPENSATING];

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var RunLauncher
     */
    private $launcher;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var WorkflowVersionGraph
     */
    private $versions;

    /**
     * @var ChainBudget
     */
    private $chainBudget;

    /**
     * @var WorkflowBudget
     */
    private $workflowBudget;

    /**
     * @param AdapterInterface          $db       The connection the replay's transaction runs on, the queue's too
     * @param JobQueue                  $jobs
     * @param WorkflowGraphReader|null  $graph    Reads the workflow's status and scope
     * @param WorkflowVersionGraph|null $versions The published versions
     * @param WorkflowBudget|null       $workflowBudget
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?WorkflowGraphReader $graph = null,
        ?WorkflowVersionGraph $versions = null,
        ?WorkflowBudget $workflowBudget = null
    ) {
        $this->db = $db;
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->versions = $versions ?: new WorkflowVersionGraph();
        $this->launcher = new RunLauncher($db, $jobs, new SubProcessPins($this->graph, $this->versions));
        $this->chainBudget = new ChainBudget($db);
        $this->workflowBudget = $workflowBudget ?: new WorkflowBudget($db);
    }

    /**
     * Replay the run.
     *
     * @param  string $runId The run to replay
     * @return string The new run's id
     * @throws RunReplayRefusal 404 when there is no such run; 422 when it cannot be replayed now.
     */
    public function replay(string $runId): string
    {
        $this->db->begin();
        try {
            $replayId = $this->launch($runId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $replayId;
    }

    /**
     * @param  string $runId
     * @return string
     */
    private function launch(string $runId): string
    {
        $original = $this->original($runId);
        $workflowId = (string) $original['workflowId'];
        $workflow = $this->graph->workflow($workflowId);
        if ($workflow === null || $workflow['status'] !== WorkflowStatus::ACTIVE) {
            throw new RunReplayRefusal('The workflow is not Active, so its runs cannot be replayed.', 422);
        }
        $version = $this->versions->latest($workflowId);
        if ($version === null) {
            throw new RunReplayRefusal('The workflow has no published version to replay the run on.', 422);
        }
        $trigger = $this->trigger((string) $version['id'], $original);
        $projectId = $original['projectId'] ?? null;
        if ($projectId !== null && $projectId !== '' && !WorkflowScope::covers($workflow['scope'] ?? [], $projectId)) {
            throw new RunReplayRefusal('The run\'s project is no longer in the workflow\'s scope.', 422);
        }
        if ($this->chainBudget->exhausted($original['chain'] ?? null)) {
            throw new RunReplayRefusal('The run\'s chain used its budget of runs.', 422);
        }
        if ($this->workflowBudget->refusal($workflowId) !== null) {
            throw new RunReplayRefusal('The workflow used its budget of runs or processing time.', 422);
        }

        $inputs = json_decode((string) ($original['inputs'] ?? ''), true);
        $replayId = $this->launcher->launch([
            'workflowId' => $workflowId,
            'workflowVersion' => (int) $version['number'],
            'workflowVersionId' => (string) $version['id'],
            'triggerNodeId' => (string) $original['triggerNodeId'],
            'eventName' => $original['eventName'] ?? null,
            // An id of its own: the original's event already started this workflow at this trigger.
            'eventId' => create_guid(),
            'entityType' => $original['entityType'] ?? null,
            'entityId' => $original['entityId'] ?? null,
            'projectId' => $projectId,
            'parentRunId' => $original['parentRunId'] ?? null,
            'chain' => $original['chain'] ?? null,
            'depth' => (int) ($original['depth'] ?? 0),
            'inputs' => is_array($inputs) ? $inputs : [],
            'actingUserId' => $original['actingUserId'] ?? null,
            'replayOfRunId' => (string) $original['id'],
        ], $trigger['kind']);
        if ($replayId === null) {
            throw new \LogicException('The replay of run ' . $runId . ' was not started.');
        }

        return $replayId;
    }

    /**
     * The run to replay, when it has ended and no sub-process called it.
     *
     * @param  string $runId
     * @return array
     */
    private function original(string $runId): array
    {
        $run = $this->db->fetchOne(
            'SELECT id, "workflowId", "workflowVersionId", "triggerNodeId", "eventName", "entityType", "entityId",'
            . ' "projectId", "parentRunId", chain, depth, status, inputs, "actingUserId"'
            . ' FROM workflow_runs WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$runId]
        );
        if (!$run) {
            throw new RunReplayRefusal('The run was not found.', 404);
        }
        if (in_array($run['status'], self::OPEN, true)) {
            throw new RunReplayRefusal('The run is still open; only an ended run can be replayed.', 422);
        }
        $pinned = $this->node((string) ($run['workflowVersionId'] ?? ''), (string) $run['triggerNodeId']);
        if (($pinned['kind'] ?? null) === NodeKindCatalog::CALLED) {
            throw new RunReplayRefusal('A run a sub-process called is replayed by replaying its caller.', 422);
        }

        return $run;
    }

    /**
     * The original's trigger node in the current version, when it is still a trigger of the same kind.
     *
     * @param  string $versionId The current version
     * @param  array  $original
     * @return array
     */
    private function trigger(string $versionId, array $original): array
    {
        $nodeId = (string) $original['triggerNodeId'];
        $node = $this->node($versionId, $nodeId);
        if ($node === null || $node['category'] !== NodeKindCatalog::TRIGGER) {
            throw new RunReplayRefusal(
                'The run\'s trigger is not in the workflow\'s current version, so the run cannot be replayed.',
                422
            );
        }
        $pinned = $this->node((string) ($original['workflowVersionId'] ?? ''), $nodeId);
        if ($pinned !== null && $pinned['kind'] !== $node['kind']) {
            throw new RunReplayRefusal(
                'The run\'s trigger is of another kind in the workflow\'s current version,'
                . ' so the run cannot be replayed.',
                422
            );
        }

        return $node;
    }

    /**
     * @param  string $versionId
     * @param  string $nodeId
     * @return array|null The version's node, null when the version or the node is not there
     */
    private function node(string $versionId, string $nodeId): ?array
    {
        if ($versionId === '') {
            return null;
        }
        foreach ($this->versions->nodes($versionId) as $node) {
            if ($node['id'] === $nodeId) {
                return $node;
            }
        }

        return null;
    }
}
