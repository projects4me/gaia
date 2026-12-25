<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\RecordLimitScopes;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowVersionGraph;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Projects the load a workflow's draft or version would add and says whether it fits (Capacity D-001, PP-018 §6.2).
 *
 * The trigger nodes' rates (`TriggerRate`) give the runs per day and the peak UTC hour; one run's cost (`RunCost`)
 * times the runs at the peak gives each lane's worker-seconds at the peak, plus the calibrated job overhead per job
 * (`CapacityBaseline`). A lane's percent is (its current usage per hour, `CurrentUsage`, + the projected peak) ÷ its
 * capacity per hour; a connection's calls at the peak are compared with its connector's rate limit (`ConnectorQuotas`)
 * and the database writes at the peak with the calibrated write rate. `CapacityVerdict` judges each check against
 * `capacity.warnPercent` and `capacity.ceilingPercent`; the worst decides.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityEstimator
{
    public const NO_CALIBRATION = 'No capacity calibration has run: a lane\'s capacity is its live workers × 3600'
        . ' worker-seconds an hour with no job overhead, and the database write check is skipped.';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var TriggerRate
     */
    private $triggerRate;

    /**
     * @var RunCost
     */
    private $runCost;

    /**
     * @var CapacityBaseline
     */
    private $baseline;

    /**
     * @var CurrentUsage
     */
    private $usage;

    /**
     * @var ConnectorQuotas
     */
    private $quotas;

    /**
     * @var LimitResolver
     */
    private $limits;

    /**
     * @var RecordLimitScopes
     */
    private $scopes;

    /**
     * @var WorkflowGraphReader
     */
    private $drafts;

    /**
     * @var WorkflowVersionGraph
     */
    private $versions;

    /**
     * @param AdapterInterface $db
     * @param TriggerRate $triggerRate
     * @param RunCost $runCost
     * @param CapacityBaseline $baseline
     * @param CurrentUsage $usage
     * @param ConnectorQuotas $quotas
     * @param LimitResolver $limits
     * @param RecordLimitScopes $scopes
     * @param WorkflowGraphReader $drafts
     * @param WorkflowVersionGraph $versions
     */
    public function __construct(
        AdapterInterface $db,
        TriggerRate $triggerRate,
        RunCost $runCost,
        CapacityBaseline $baseline,
        CurrentUsage $usage,
        ConnectorQuotas $quotas,
        LimitResolver $limits,
        RecordLimitScopes $scopes,
        WorkflowGraphReader $drafts,
        WorkflowVersionGraph $versions
    ) {
        $this->db = $db;
        $this->triggerRate = $triggerRate;
        $this->runCost = $runCost;
        $this->baseline = $baseline;
        $this->usage = $usage;
        $this->quotas = $quotas;
        $this->limits = $limits;
        $this->scopes = $scopes;
        $this->drafts = $drafts;
        $this->versions = $versions;
    }

    /**
     * An estimator on the application's database, limits and runtime settings.
     *
     * @return self
     */
    public static function create(): self
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');

        return new self(
            $db,
            new TriggerRate($db),
            new RunCost($db),
            new CapacityBaseline($db, new CapacityMeasurements($db), RuntimeConfig::fromSettings()->heartbeatDeadlineSeconds()),
            new CurrentUsage($db),
            new ConnectorQuotas($db),
            LimitResolver::fromConfig(),
            new RecordLimitScopes(),
            new WorkflowGraphReader(),
            new WorkflowVersionGraph()
        );
    }

    /**
     * @param string $workflowId
     * @param string|null $versionId A version of the workflow; null for its draft
     * @param \DateTimeImmutable|null $now Now when null
     * @return array{expectedRunsPerDay: float, peak: array{hour: int, runs: float},
     *     lanes: array<string, array{secondsAtPeak: float, percentOfCapacity: float|null}>,
     *     quotas: array[], dbWritesPerDay: float, dbWritePercent: float|null, verdict: string, advice: string[],
     *     notes: string[]}
     * @throws CapacityTargetNotFound When the workflow or the version is not found
     */
    public function estimate(string $workflowId, ?string $versionId, ?\DateTimeImmutable $now = null): array
    {
        $now = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $workflow = $this->drafts->workflow($workflowId);
        if ($workflow === null) {
            throw new CapacityTargetNotFound(CapacityTargetNotFound::WORKFLOW, "No workflow {$workflowId}.");
        }
        if ($versionId !== null && !$this->isVersionOf($versionId, $workflowId)) {
            throw new CapacityTargetNotFound(CapacityTargetNotFound::VERSION, "No version {$versionId} of workflow {$workflowId}.");
        }
        $nodes = $versionId === null ? $this->drafts->nodes($workflowId) : $this->versions->nodes($versionId);
        $workspaceId = $workflow['workspaceId'] ?? null;
        $notes = [];

        $hours = $this->hourlyRuns($nodes, $workspaceId, count($workflow['scope'] ?? []), $now, $notes);
        $peakRuns = max($hours);
        $peakHour = (int) array_search($peakRuns, $hours, true);
        $runsPerDay = array_sum($hours);

        $cost = $this->runCost->of($workflowId, $versionId, $nodes, $workspaceId, $this->itemsPerRun($workflowId));
        if ($cost['note'] !== null) {
            $notes[] = $cost['note'];
        }
        $baseline = $this->baseline->read(array_keys($cost['lanes']));
        if (!$baseline['calibrated']) {
            $notes[] = self::NO_CALIBRATION;
        }

        $judge = new CapacityVerdict(
            (float) $this->limits->effective('capacity.warnPercent'),
            (float) $this->limits->effective('capacity.ceilingPercent')
        );
        $verdict = CapacityVerdict::FITS;
        $advice = [];

        $lanes = [];
        $usage = $this->usage->secondsPerHour($now);
        foreach ($cost['lanes'] as $lane => $laneCost) {
            $capacity = $baseline['lanes'][$lane];
            $atPeak = $peakRuns * ($laneCost['seconds'] + $laneCost['jobs'] * $capacity['jobOverheadMs'] / 1000);
            $load = ($usage[$lane] ?? 0.0) + $atPeak;
            $percent = $capacity['workerSecondsPerHour'] > 0
                ? $load / $capacity['workerSecondsPerHour'] * 100
                : ($load > 0 ? null : 0.0);
            $lanes[$lane] = ['secondsAtPeak' => self::round($atPeak), 'percentOfCapacity' => self::round($percent)];
            $verdict = $this->judge($judge, $percent, $verdict, $advice, CapacityVerdict::laneAdvice($lane, $percent));
        }

        $quotas = [];
        foreach ($cost['calls'] as $connectionId => $calls) {
            $limit = $this->quotas->callsPerHour((string) $connectionId);
            if ($limit === null) {
                continue;
            }
            $atPeak = $peakRuns * $calls['calls'];
            $percent = $atPeak / $limit * 100;
            $quotas[] = [
                'connector' => $calls['connector'],
                'connectionId' => (string) $connectionId,
                'callsAtPeak' => self::round($atPeak),
                'limit' => self::round($limit),
                'percent' => self::round($percent),
            ];
            $verdict = $this->judge($judge, $percent, $verdict, $advice, CapacityVerdict::quotaAdvice($calls['connector'], $percent));
        }

        $writePercent = null;
        if ($baseline['dbWritesPerHour'] !== null && $baseline['dbWritesPerHour'] > 0) {
            $writePercent = $peakRuns * $cost['dbWrites'] / $baseline['dbWritesPerHour'] * 100;
            $verdict = $this->judge($judge, $writePercent, $verdict, $advice, CapacityVerdict::writeAdvice($writePercent));
        }

        return [
            'expectedRunsPerDay' => self::round($runsPerDay),
            'peak' => ['hour' => $peakHour, 'runs' => self::round($peakRuns)],
            'lanes' => $lanes,
            'quotas' => $quotas,
            'dbWritesPerDay' => self::round($runsPerDay * $cost['dbWrites']),
            'dbWritePercent' => self::round($writePercent),
            'verdict' => $verdict,
            'advice' => $advice,
            'notes' => $notes,
        ];
    }

    /**
     * The runs the graph's trigger nodes start, averaged per UTC hour of the day.
     *
     * @param array[] $nodes
     * @param string|null $workspaceId
     * @param int $projects The projects of the workflow's scope
     * @param \DateTimeImmutable $now
     * @param string[] $notes Gets the notes of triggers whose rate is unknown
     * @return float[] 24 numbers
     */
    private function hourlyRuns(array $nodes, ?string $workspaceId, int $projects, \DateTimeImmutable $now, array &$notes): array
    {
        $hours = array_fill(0, 24, 0.0);
        foreach ($nodes as $node) {
            if (($node['category'] ?? null) !== NodeKindCatalog::TRIGGER) {
                continue;
            }
            $rate = $this->triggerRate->hourly($node, $workspaceId, $now, $projects);
            if ($rate['note'] !== null && !in_array($rate['note'], $notes, true)) {
                $notes[] = $rate['note'];
            }
            foreach ($rate['hours'] ?? [] as $hour => $runs) {
                $hours[$hour] += $runs;
            }
        }

        return $hours;
    }

    /**
     * Judges one check, adding its advice when it exceeds, and returns the worse verdict.
     *
     * @param CapacityVerdict $judge
     * @param float|null $percent
     * @param string $verdict The verdict so far
     * @param string[] $advice
     * @param string $exceeded The advice when the check exceeds
     * @return string
     */
    private function judge(CapacityVerdict $judge, ?float $percent, string $verdict, array &$advice, string $exceeded): string
    {
        $check = $judge->of($percent);
        if ($check === CapacityVerdict::EXCEEDS) {
            $advice[] = $exceeded;
        }

        return CapacityVerdict::worse($verdict, $check);
    }

    /**
     * @param string $workflowId
     * @return int The effective workflow.itemsPerRun of the workflow
     */
    private function itemsPerRun(string $workflowId): int
    {
        $scope = $this->scopes->scopes(LimitDefinition::LAYER_WORKFLOW, [$workflowId])[$workflowId] ?? LimitScope::system();

        return (int) $this->limits->effective('workflow.itemsPerRun', $scope);
    }

    /**
     * @param string $versionId
     * @param string $workflowId
     * @return bool
     */
    private function isVersionOf(string $versionId, string $workflowId): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 AS found FROM workflow_versions WHERE id = ? AND "workflowId" = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$versionId, $workflowId]
        );
    }

    /**
     * @param float|null $value
     * @return float|null
     */
    private static function round(?float $value): ?float
    {
        return $value === null ? null : round($value, 2);
    }
}
