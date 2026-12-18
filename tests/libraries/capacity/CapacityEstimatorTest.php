<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Capacity;

use Gaia\Libraries\Capacity\CapacityBaseline;
use Gaia\Libraries\Capacity\CapacityEstimator;
use Gaia\Libraries\Capacity\CapacityMeasurements;
use Gaia\Libraries\Capacity\CapacityVerdict;
use Gaia\Libraries\Capacity\ConnectorQuotas;
use Gaia\Libraries\Capacity\CurrentUsage;
use Gaia\Libraries\Capacity\RunCost;
use Gaia\Libraries\Capacity\TriggerRate;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\RateLimit;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\RecordLimitScopes;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowVersionGraph;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the capacity estimate (Capacity D-001) on the test database. Each test runs in a transaction
 * that is rolled back; "now" is in June 2000, so no live job attempt or event rate counts. The workflow's draft and
 * the live workers and connector class are stubbed; the event rates, dry runs, cost profiles, calibrations and
 * connections are rows.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityEstimatorTest extends TestCase
{
    private const NOW = '2000-06-01 12:30:00';

    private const EVENT = 'issue.modified';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $workflowId;

    /**
     * @var string
     */
    private $workspaceId;

    /**
     * @var string
     */
    private $connectionId;

    /**
     * @var string[] The workflow's project scope
     */
    private $scope = ['p1'];

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->db->begin();
        $this->db->execute('DELETE FROM cost_profiles');
        $this->db->execute('DELETE FROM capacity_calibrations');
        $this->workflowId = create_guid();
        $this->workspaceId = create_guid();
        $this->connectionId = create_guid();
        $this->db->execute(
            'INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, status,'
            . ' "failureStreak", "circuitState", "circuitOpenings", "createdUser", "createdUserName",'
            . ' "modifiedUser", "modifiedUserName", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, \'zzconn\', \'1\', \'test\', \'active\', 0, \'closed\', 0, \'u\', \'u\', \'u\','
            . ' \'u\', ?, ?, false)',
            [$this->connectionId, $this->workspaceId, self::NOW, self::NOW]
        );
    }

    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
    }

    public function testAnEventTriggeredWorkflowWithHistoryAndADryRunFits()
    {
        $this->eventHistory();
        $this->dryRun();
        $this->profile('node', 'set_field', 200, 1);
        $this->calibration();

        $estimate = $this->estimator($this->eventDraft(), 100)
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertSame(18.0, $estimate['expectedRunsPerDay']);
        $this->assertSame(['hour' => 9, 'runs' => 14.0], $estimate['peak']);
        // internal: (trigger 5 ms + set_field max(20 ms, p95 200 ms) + 2 jobs × 50 ms overhead) × 14 runs
        $this->assertSame(['secondsAtPeak' => 4.27, 'percentOfCapacity' => 0.06], $estimate['lanes']['internal']);
        // external: (connector step 30 ms + 100 ms overhead) × 14 runs, on 3600 worker-seconds
        $this->assertSame(['secondsAtPeak' => 1.82, 'percentOfCapacity' => 0.05], $estimate['lanes']['external']);
        $this->assertSame([[
            'connector' => 'zzconn',
            'connectionId' => $this->connectionId,
            'callsAtPeak' => 14.0,
            'limit' => 100.0,
            'percent' => 14.0,
        ]], $estimate['quotas']);
        $this->assertSame(18.0, $estimate['dbWritesPerDay']);
        $this->assertSame(0.01, $estimate['dbWritePercent']);
        $this->assertSame(CapacityVerdict::FITS, $estimate['verdict']);
        $this->assertSame([], $estimate['advice']);
        $this->assertSame([], $estimate['notes']);
    }

    public function testTheSameWorkflowWithAQuotaAt140PercentExceedsWithAdvice()
    {
        $this->eventHistory();
        $this->dryRun();
        $this->calibration();

        $estimate = $this->estimator($this->eventDraft(), 10)
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertSame(140.0, $estimate['quotas'][0]['percent']);
        $this->assertSame(CapacityVerdict::EXCEEDS, $estimate['verdict']);
        $this->assertSame([CapacityVerdict::quotaAdvice('zzconn', 140.0)], $estimate['advice']);
        $this->assertStringContainsString('batch the calls, or schedule the workflow off-peak', $estimate['advice'][0]);
    }

    public function testNoCalibrationAndNoDryRunGiveAVerdictWithBothNotes()
    {
        $this->eventHistory();

        $estimate = $this->estimator($this->eventDraft(), null, ['internal' => 1, 'external' => 1])
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertSame(CapacityVerdict::FITS, $estimate['verdict']);
        $this->assertSame([RunCost::NO_DRY_RUN, CapacityEstimator::NO_CALIBRATION], $estimate['notes']);
        $this->assertNull($estimate['dbWritePercent']);
        $this->assertSame(['internal', 'external'], array_keys($estimate['lanes']));
        // every node counted once with no profile, on one live worker per lane
        $this->assertSame(['secondsAtPeak' => 0.0, 'percentOfCapacity' => 0.0], $estimate['lanes']['internal']);
        $this->assertSame([], $estimate['quotas']);
    }

    public function testALaneWithNoWorkersExceedsWithAdvice()
    {
        $this->eventHistory();
        $this->profile('node', 'set_field', 200, 1);

        $estimate = $this->estimator($this->eventDraft(), null, ['internal' => 0, 'external' => 1])
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertNull($estimate['lanes']['internal']['percentOfCapacity']);
        $this->assertSame(CapacityVerdict::EXCEEDS, $estimate['verdict']);
        $this->assertSame([CapacityVerdict::laneAdvice('internal', null)], $estimate['advice']);
    }

    public function testAScheduleTriggersRateComesFromItsOccurrences()
    {
        $nodes = [
            ['id' => 'n1', 'category' => 'trigger', 'kind' => 'schedule', 'config' => ['cron' => '0 9,17 * * *', 'timezone' => 'UTC']],
            ['id' => 'n2', 'category' => 'action', 'kind' => 'set_field', 'config' => []],
        ];

        $estimate = $this->estimator($nodes, null, ['internal' => 1])
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertSame(2.0, $estimate['expectedRunsPerDay']);
        $this->assertSame(['hour' => 9, 'runs' => 1.0], $estimate['peak']);
    }

    public function testAScheduleStartsOneRunPerProjectOfTheScope()
    {
        $this->scope = ['p1', 'p2'];
        $nodes = [
            ['id' => 'n1', 'category' => 'trigger', 'kind' => 'schedule', 'config' => ['cron' => '0 9 * * *', 'timezone' => 'UTC']],
            ['id' => 'n2', 'category' => 'action', 'kind' => 'set_field', 'config' => []],
        ];

        $estimate = $this->estimator($nodes, null, ['internal' => 1])
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertSame(2.0, $estimate['expectedRunsPerDay']);
        $this->assertSame(['hour' => 9, 'runs' => 2.0], $estimate['peak']);
    }

    public function testACalledTriggerIsNotCountedAndNoted()
    {
        $nodes = [['id' => 'n1', 'category' => 'trigger', 'kind' => 'called', 'config' => []]];

        $estimate = $this->estimator($nodes, null, ['internal' => 1])
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        $this->assertSame(0.0, $estimate['expectedRunsPerDay']);
        $this->assertStringContainsString('rate is unknown', $estimate['notes'][0]);
    }

    public function testALoopStepCountsItsCalledRunsPerItem()
    {
        $this->eventHistory();
        $this->calibration();
        $item = ['steps' => [['kind' => 'set_field', 'status' => 'done', 'cost' => ['durationMs' => 10, 'dbWrites' => 1]]]];
        $this->dryRun([
            ['kind' => self::EVENT, 'status' => 'done', 'cost' => ['durationMs' => 0, 'dbWrites' => 0]],
            [
                'kind' => 'loop_over',
                'status' => 'done',
                'cost' => ['durationMs' => 999, 'dbWrites' => 3],
                'effect' => ['type' => 'loop', 'count' => 4, 'runs' => [$item, $item]],
            ],
        ]);

        $estimate = $this->estimator($this->eventDraft(), null)
            ->estimate($this->workflowId, null, new \DateTimeImmutable(self::NOW));

        // two recorded runs stand for four items: four writes a run, the loop step's own figures not counted again
        $this->assertSame(72.0, $estimate['dbWritesPerDay']);
    }

    public function testAVersionOfAnotherWorkflowIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->estimator($this->eventDraft(), null)->estimate($this->workflowId, create_guid(), new \DateTimeImmutable(self::NOW));
    }

    /**
     * @param array[] $nodes The draft's nodes
     * @param int|null $callsPerHour The connector's rate limit; none when null
     * @param array<string, int> $liveWorkers
     * @return CapacityEstimator
     */
    private function estimator(array $nodes, ?int $callsPerHour, array $liveWorkers = []): CapacityEstimator
    {
        $drafts = $this->createMock(WorkflowGraphReader::class);
        $drafts->method('workflow')->willReturn(
            ['id' => $this->workflowId, 'workspaceId' => $this->workspaceId, 'scope' => $this->scope]
        );
        $drafts->method('nodes')->willReturn($nodes);

        $limits = new ConnectorLimits();
        if ($callsPerHour !== null) {
            $limits = $limits->withRateLimit(new RateLimit($callsPerHour, 3600));
        }
        $connector = $this->createMock(Connector::class);
        $connector->method('limits')->willReturn($limits);
        $operations = $this->getMockBuilder(ConnectorOperations::class)->onlyMethods(['connector'])->getMock();
        $operations->method('connector')->willReturn($connector);

        $measurements = $this->createMock(CapacityMeasurements::class);
        $measurements->method('liveWorkers')->willReturnCallback(function (array $lanes) use ($liveWorkers) {
            $counts = [];
            foreach ($lanes as $lane) {
                $counts[$lane] = $liveWorkers[$lane] ?? 0;
            }

            return $counts;
        });

        return new CapacityEstimator(
            $this->db,
            new TriggerRate($this->db, $operations),
            new RunCost($this->db, null, $operations),
            new CapacityBaseline($this->db, $measurements, 60),
            new CurrentUsage($this->db),
            new ConnectorQuotas($this->db, $operations),
            LimitResolver::fromConfig(),
            new RecordLimitScopes(),
            $drafts,
            new WorkflowVersionGraph()
        );
    }

    /**
     * @return array[] An event trigger, an internal write and a connector action
     */
    private function eventDraft(): array
    {
        return [
            ['id' => 'n1', 'category' => 'trigger', 'kind' => self::EVENT, 'config' => []],
            ['id' => 'n2', 'category' => 'action', 'kind' => 'set_field', 'config' => []],
            ['id' => 'n3', 'category' => 'action', 'kind' => 'connector_action', 'config' => ['connection' => 'test', 'operation' => 'send']],
        ];
    }

    /**
     * 28 days of the event in the workspace: 14 at 09:00 and 4 at 14:00 each day, rows outside the window, plus another workspace's.
     *
     * @return void
     */
    private function eventHistory(): void
    {
        // The window is the 28 days before the current hour: 2000-05-04 12:00 to 2000-06-01 12:00.
        $start = new \DateTimeImmutable('2000-05-04 00:00:00');
        for ($day = 0; $day < 28; $day++) {
            $date = $start->modify("+{$day} days");
            $this->eventRate($this->workspaceId, $date->modify('+1 day')->format('Y-m-d 09:00:00'), 14);
            $this->eventRate($this->workspaceId, $date->format('Y-m-d 14:00:00'), 4);
            $this->eventRate(create_guid(), $date->format('Y-m-d 10:00:00'), 500);
        }
        // outside the window
        $this->eventRate($this->workspaceId, '2000-05-04 11:00:00', 1000);
        $this->eventRate($this->workspaceId, '2000-06-01 12:00:00', 1000);
    }

    /**
     * @param string $workspaceId
     * @param string $hourStart
     * @param int $count
     * @return void
     */
    private function eventRate(string $workspaceId, string $hourStart, int $count): void
    {
        $this->db->execute(
            'INSERT INTO event_rates (id, "workspaceId", source, name, "connectionId", "hourStart", count)'
            . ' VALUES (?, ?, \'event\', ?, NULL, ?, ?)',
            [create_guid(), $workspaceId, self::EVENT, $hourStart, $count]
        );
    }

    /**
     * A done dry run of the draft.
     *
     * @param array[]|null $steps The trigger, a set_field and a connector request when null
     * @return void
     */
    private function dryRun(?array $steps = null): void
    {
        $steps = $steps ?? [
            ['kind' => self::EVENT, 'status' => 'done', 'cost' => ['durationMs' => 5, 'dbWrites' => 0]],
            ['kind' => 'set_field', 'status' => 'done', 'cost' => ['durationMs' => 20, 'dbWrites' => 1]],
            [
                'kind' => 'connector_action',
                'status' => 'done',
                'cost' => ['durationMs' => 30, 'dbWrites' => 0],
                'effect' => [
                    'type' => 'connector_request',
                    'connectionId' => $this->connectionId,
                    'connector' => 'zzconn',
                    'operation' => 'send',
                ],
            ],
        ];
        $this->db->execute(
            'INSERT INTO workflow_dry_runs (id, "workflowId", source, sample, status, result, "createdUser",'
            . ' "createdUserName", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, \'draft\', \'{}\', \'done\', ?, \'1\', \'u\', ?, ?, false)',
            [create_guid(), $this->workflowId, json_encode(['steps' => $steps]), self::NOW, self::NOW]
        );
    }

    /**
     * @param string $type
     * @param string $key
     * @param float $p95DurationMs
     * @param float $p95DbWrites
     * @return void
     */
    private function profile(string $type, string $key, float $p95DurationMs, float $p95DbWrites): void
    {
        $this->db->execute(
            'INSERT INTO cost_profiles (id, "subjectType", "subjectKey", "p95DurationMs", "p95DbWrites", "sampleCount",'
            . ' "windowDays", "computedAt") VALUES (?, ?, ?, ?, ?, 5, 7, ?)',
            [create_guid(), $type, $key, $p95DurationMs, $p95DbWrites, self::NOW]
        );
    }

    /**
     * A done calibration: internal 2 workers with 50 ms overhead, external 1 with 100 ms, 100,000 writes an hour.
     *
     * @return void
     */
    private function calibration(): void
    {
        $result = [
            'lanes' => [
                'internal' => ['workers' => 2, 'workerSecondsPerHour' => 7200, 'jobOverheadMs' => ['p50' => 40, 'p95' => 50]],
                'external' => ['workers' => 1, 'workerSecondsPerHour' => 3600, 'jobOverheadMs' => ['p50' => 80, 'p95' => 100]],
            ],
            'dbWritesPerHour' => 100000,
            'dbConnections' => null,
            'measuredAt' => self::NOW,
        ];
        $this->db->execute(
            'INSERT INTO capacity_calibrations (id, status, result, "createdUser", "createdUserName", "dateCreated",'
            . ' "dateModified", deleted) VALUES (?, \'done\', ?, \'1\', \'u\', ?, ?, false)',
            [create_guid(), json_encode($result), self::NOW, self::NOW]
        );
    }
}
