<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Workflows\ConnectorAction;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\DryRunCalls;
use Gaia\Libraries\Workflows\DryRunConnectorStep;
use Gaia\Libraries\Workflows\DryRunRequest;
use Gaia\Libraries\Workflows\DryRunStatus;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\RunJoin;
use Gaia\Libraries\Workflows\SideEffectClass;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * What one run of a workflow's graph costs (Capacity D-001): the worker-seconds and jobs per lane, the connector calls
 * per connection and the database writes.
 *
 * It takes the steps of the latest done `Workflowdryrun` of the same graph (`source` the version id, or `draft`).
 * Each step costs the larger of its dry-run cost and the `Costprofile` p95 of its node kind and, for a connector
 * request, of its connector operation. A sub-process step adds its called run's steps; a loop step adds its called runs'
 * steps per item, times the dry run's item count capped by `workflow.itemsPerRun` (the calling step itself counts at its
 * kind's profile, as its dry-run figures already hold the called runs'). With no dry run, every node of the graph
 * counts once at its profile, and a connector action one call (noted).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunCost
{
    public const NO_DRY_RUN = 'No finished dry run of this graph: every node counts once, at its cost profile.';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var NodeKindCatalog
     */
    private $kinds;

    /**
     * @var ConnectorOperations
     */
    private $operations;

    /**
     * @var array<string, array{durationMs: float, dbWrites: float}> p95 by "<subjectType>|<subjectKey>"
     */
    private $profiles = [];

    /**
     * @param AdapterInterface $db
     * @param NodeKindCatalog|null $kinds Picks a step's lane
     * @param ConnectorOperations|null $operations Finds a connector action's connection when there is no dry run
     */
    public function __construct(AdapterInterface $db, ?NodeKindCatalog $kinds = null, ?ConnectorOperations $operations = null)
    {
        $this->db = $db;
        $this->kinds = $kinds ?: new NodeKindCatalog();
        $this->operations = $operations ?: new ConnectorOperations();
    }

    /**
     * @param string $workflowId
     * @param string|null $versionId Null for the draft
     * @param array[] $nodes The graph's nodes (id, kind, config), counted when there is no dry run
     * @param string|null $workspaceId The workflow's workspace, where a connector action's connection is found
     * @param int $itemsPerRun The most items a loop runs (workflow.itemsPerRun)
     * @return array{lanes: array<string, array{seconds: float, jobs: float}>,
     *     calls: array<string, array{connector: string, calls: float}>, dbWrites: float, note: string|null}
     */
    public function of(string $workflowId, ?string $versionId, array $nodes, ?string $workspaceId, int $itemsPerRun): array
    {
        $this->profiles = $this->loadProfiles();
        $cost = ['lanes' => [], 'calls' => [], 'dbWrites' => 0.0, 'note' => null];
        $dryRun = $this->latestDryRun($workflowId, $versionId ?? DryRunRequest::DRAFT);
        if ($dryRun === null) {
            foreach ($nodes as $node) {
                $this->addNode($cost, $node, $workspaceId);
            }
            $cost['note'] = self::NO_DRY_RUN;

            return $cost;
        }
        $this->addSteps($cost, $dryRun['steps'], 1.0, max(1, $itemsPerRun));

        return $cost;
    }

    /**
     * @param array $cost
     * @param array[] $steps A dry run's steps
     * @param float $times How many times these steps run per run
     * @param int $itemsPerRun
     * @return void
     */
    private function addSteps(array &$cost, array $steps, float $times, int $itemsPerRun): void
    {
        foreach ($steps as $step) {
            if (!is_array($step) || ($step['status'] ?? null) === RunJoin::ARRIVED) {
                continue;
            }
            $kind = (string) ($step['kind'] ?? '');
            $effect = is_array($step['effect'] ?? null) ? $step['effect'] : [];
            $type = $effect['type'] ?? null;
            $profile = $this->profile(CostProfiler::SUBJECT_NODE, $kind);
            if ($type === DryRunCalls::CALL || $type === DryRunCalls::LOOP) {
                // The step's dry-run figures hold its called runs', which are counted below.
                $this->add($cost, $kind, $profile['durationMs'], $profile['dbWrites'], $times);
                $this->addCalled($cost, $effect, $times, $itemsPerRun);
                continue;
            }
            $measured = is_array($step['cost'] ?? null) ? $step['cost'] : [];
            $ms = max((float) ($measured['durationMs'] ?? $step['durationMs'] ?? 0), $profile['durationMs']);
            if ($type === DryRunConnectorStep::CONNECTOR_REQUEST) {
                $connector = (string) ($effect['connector'] ?? '');
                $operation = $this->profile(CostProfiler::SUBJECT_OPERATION, $connector . ':' . ($effect['operation'] ?? ''));
                $ms = max($ms, $operation['durationMs']);
                $this->addCall($cost, (string) ($effect['connectionId'] ?? ''), $connector, $times);
            }
            $this->add($cost, $kind, $ms, max((float) ($measured['dbWrites'] ?? 0), $profile['dbWrites']), $times);
        }
    }

    /**
     * @param array $cost
     * @param array $effect A call or loop effect with the called dry runs
     * @param float $times
     * @param int $itemsPerRun
     * @return void
     */
    private function addCalled(array &$cost, array $effect, float $times, int $itemsPerRun): void
    {
        if ($effect['type'] === DryRunCalls::CALL) {
            $run = is_array($effect['run'] ?? null) ? $effect['run'] : [];
            $this->addSteps($cost, is_array($run['steps'] ?? null) ? $run['steps'] : [], $times, $itemsPerRun);

            return;
        }
        $runs = array_values(array_filter(is_array($effect['runs'] ?? null) ? $effect['runs'] : [], 'is_array'));
        if ($runs === []) {
            return;
        }
        $items = min((int) ($effect['count'] ?? count($runs)), $itemsPerRun);
        // Each called run stands for its share of the items.
        $share = $times * $items / count($runs);
        foreach ($runs as $run) {
            $this->addSteps($cost, is_array($run['steps'] ?? null) ? $run['steps'] : [], $share, $itemsPerRun);
        }
    }

    /**
     * A graph node counted once, with no dry run.
     *
     * @param array $cost
     * @param array $node
     * @param string|null $workspaceId
     * @return void
     */
    private function addNode(array &$cost, array $node, ?string $workspaceId): void
    {
        $kind = (string) ($node['kind'] ?? '');
        $profile = $this->profile(CostProfiler::SUBJECT_NODE, $kind);
        $ms = $profile['durationMs'];
        if ($kind === ConnectorAction::KIND) {
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $connection = $this->operations->connection($workspaceId, (string) ($config['connection'] ?? ''));
            if ($connection !== null) {
                $key = $connection['connectorKey'];
                $operation = $this->profile(CostProfiler::SUBJECT_OPERATION, $key . ':' . ($config['operation'] ?? ''));
                $ms = max($ms, $operation['durationMs']);
                $this->addCall($cost, $connection['id'], $key, 1.0);
            }
        }
        $this->add($cost, $kind, $ms, $profile['dbWrites'], 1.0);
    }

    /**
     * @param array $cost
     * @param string $kind
     * @param float $ms
     * @param float $dbWrites
     * @param float $times
     * @return void
     */
    private function add(array &$cost, string $kind, float $ms, float $dbWrites, float $times): void
    {
        $lane = $this->laneOf($kind);
        $cost['lanes'][$lane] = $cost['lanes'][$lane] ?? ['seconds' => 0.0, 'jobs' => 0.0];
        $cost['lanes'][$lane]['seconds'] += $ms / 1000 * $times;
        $cost['lanes'][$lane]['jobs'] += $times;
        $cost['dbWrites'] += $dbWrites * $times;
    }

    /**
     * @param array $cost
     * @param string $connectionId
     * @param string $connector
     * @param float $times
     * @return void
     */
    private function addCall(array &$cost, string $connectionId, string $connector, float $times): void
    {
        $cost['calls'][$connectionId] = $cost['calls'][$connectionId] ?? ['connector' => $connector, 'calls' => 0.0];
        $cost['calls'][$connectionId]['calls'] += $times;
    }

    /**
     * The lane a step of the kind runs on; internal for a kind the catalog does not know.
     *
     * @param string $kind
     * @return string
     */
    private function laneOf(string $kind): string
    {
        try {
            return (string) $this->kinds->laneOf($kind);
        } catch (\InvalidArgumentException $e) {
            return SideEffectClass::LANE_INTERNAL;
        }
    }

    /**
     * @param string $type
     * @param string $key
     * @return array{durationMs: float, dbWrites: float} Zero when there is no profile
     */
    private function profile(string $type, string $key): array
    {
        return $this->profiles[$type . '|' . $key] ?? ['durationMs' => 0.0, 'dbWrites' => 0.0];
    }

    /**
     * @return array<string, array{durationMs: float, dbWrites: float}>
     */
    private function loadProfiles(): array
    {
        $profiles = [];
        $rows = $this->db->fetchAll(
            'SELECT "subjectType", "subjectKey", "p95DurationMs", "p95DbWrites" FROM cost_profiles',
            Enum::FETCH_ASSOC
        );
        foreach ($rows as $row) {
            $profiles[$row['subjectType'] . '|' . $row['subjectKey']] = [
                'durationMs' => (float) $row['p95DurationMs'],
                'dbWrites' => (float) $row['p95DbWrites'],
            ];
        }

        return $profiles;
    }

    /**
     * @param string $workflowId
     * @param string $source draft or a version id
     * @return array|null The trace of the latest done dry run, with its steps
     */
    private function latestDryRun(string $workflowId, string $source): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT result FROM workflow_dry_runs WHERE "workflowId" = ? AND source = ? AND status = ? AND deleted = false'
            . ' AND result IS NOT NULL ORDER BY "dateModified" DESC, id DESC LIMIT 1',
            Enum::FETCH_ASSOC,
            [$workflowId, $source, DryRunStatus::DONE]
        );
        $result = $row ? json_decode((string) $row['result'], true) : null;

        return is_array($result) && is_array($result['steps'] ?? null) ? $result : null;
    }
}
