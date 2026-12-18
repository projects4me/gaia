<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Capacity;

use Gaia\Libraries\Capacity\CalibrationStatus;
use Gaia\Libraries\Capacity\CapacityCalibrationJob;
use Gaia\Libraries\Capacity\CapacityMeasurements;
use Gaia\Libraries\Capacity\InstallCalibration;
use Gaia\Libraries\Runtime\CorePressure;
use Gaia\Libraries\Runtime\Handlers\CapacityCalibrateHandler;
use Gaia\Libraries\Runtime\Handlers\CapacityProbeHandler;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\PressureState;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the capacity calibration (Runtime D-016) on the test database, run through a draining worker:
 * a calibration fills its result for every lane with a live worker, a lane without one is recorded with 0 workers
 * and its probes are cancelled once the time budget is up, a calibration under core pressure is skipped, a job that
 * runs out of attempts fails it, and the install task creates one only when none is done or under way. The collect
 * job is due a few seconds later, so the test makes it due; the clock is the test's. The test deletes its own rows
 * and puts back the calibrations it hid. A drain that takes longer than the collect job's delay runs it too, so the
 * tests do not expect the calibration still running after the first drain.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityCalibrationTest extends TestCase
{
    private const LANES = ['internal', 'external', 'agent', 'bulk'];

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface The shared `db`: the work connection
     */
    private $db;

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $control;

    /**
     * @var int The test's clock, unix seconds
     */
    private $now;

    /**
     * @var string[] This test's calibrations
     */
    private $calibrations = [];

    /**
     * @var string[] This test's worker rows
     */
    private $workers = [];

    /**
     * @var string[] Calibrations of other tests hidden while the install task is tested
     */
    private $hidden = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->db = $di->getShared('db');
        $this->control = $di->get('db');
        $this->now = time();
        $this->calibrations = [];
        $this->workers = [];
        $this->hidden = [];
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ([$this->db, $this->control] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        foreach ($this->calibrations as $id) {
            $jobs = 'SELECT id FROM jobs WHERE kind IN (?, ?) AND payload::jsonb->>\'calibrationId\' = ?';
            $bind = [CapacityCalibrationJob::KIND, CapacityCalibrationJob::PROBE_KIND, $id];
            $this->db->execute('DELETE FROM job_attempts WHERE "jobId" IN (' . $jobs . ')', $bind);
            $this->db->execute('DELETE FROM jobs WHERE id IN (' . $jobs . ')', $bind);
            $this->db->execute('DELETE FROM capacity_calibrations WHERE id = ?', [$id]);
        }
        foreach ($this->workers as $id) {
            $this->db->execute('DELETE FROM workers WHERE id = ?', [$id]);
        }
        foreach ($this->hidden as $id) {
            $this->db->execute('UPDATE capacity_calibrations SET deleted = false WHERE id = ?', [$id]);
        }
        $this->control->close();
    }

    /**
     * Every lane has a live worker: the start job measures the writes and queues 50 probes per lane, the probes run,
     * and the collect job stores, per lane, the workers, their worker-seconds an hour and the overhead per probe.
     *
     * @return void
     */
    public function testACalibrationFillsTheResultForEveryLaneWithAWorker()
    {
        $this->worker('internal,agent');
        $this->worker('external,bulk');
        $id = $this->calibration();

        $this->runner()->drain(self::LANES);
        $this->assertSame(200, $this->probeCount($id, 'succeeded'));

        $this->makeCollectDue($id);
        $this->runner()->drain(self::LANES);

        $row = $this->row($id);
        $this->assertSame(CalibrationStatus::DONE, $row['status']);
        $result = json_decode($row['result'], true);
        $this->assertSame(['bulk', 'internal', 'external', 'agent'], array_keys($result['lanes']));
        foreach (self::LANES as $lane) {
            $calibrated = $result['lanes'][$lane];
            $this->assertGreaterThanOrEqual(1, $calibrated['workers'], $lane);
            $this->assertSame($calibrated['workers'] * 3600, $calibrated['workerSecondsPerHour'], $lane);
            $this->assertIsArray($calibrated['jobOverheadMs'], $lane);
            $this->assertGreaterThanOrEqual(0, $calibrated['jobOverheadMs']['p50'], $lane);
            $this->assertGreaterThanOrEqual($calibrated['jobOverheadMs']['p50'], $calibrated['jobOverheadMs']['p95']);
            $this->assertSame(['run' => 50, 'cancelled' => 0], $calibrated['probes'], $lane);
        }
        $this->assertGreaterThan(0, $result['dbWritesPerHour']);
        $this->assertGreaterThan(0, $result['dbConnections']['max']);
        $this->assertNotEmpty($result['measuredAt']);
        $this->assertNull(
            $this->db->fetchColumn('SELECT to_regclass(\'capacity_calibration_writes\')'),
            'the benchmark table is rolled back'
        );
    }

    /**
     * The external lane's probes never run (no worker drains it): the collect job looks again while the budget lasts,
     * then cancels them and records the lane with what ran.
     *
     * @return void
     */
    public function testALaneWithNoWorkerIsRecordedAsZeroAndItsProbesAreCancelledAfterTheBudget()
    {
        $this->worker('internal,agent,bulk');
        $id = $this->calibration();

        $this->runner()->drain(['internal', 'agent', 'bulk']);
        $this->makeCollectDue($id);
        $this->runner()->drain(['internal']);
        $this->assertSame(CalibrationStatus::RUNNING, $this->row($id)['status'], 'looks again within the budget');
        $this->assertSame(50, $this->probeCount($id, 'queued'));

        $this->now += (new RuntimeConfig())->timeBudgetSeconds(CapacityCalibrationJob::KIND);
        $this->makeCollectDue($id);
        $this->runner()->drain(['internal']);

        $row = $this->row($id);
        $this->assertSame(CalibrationStatus::DONE, $row['status']);
        $result = json_decode($row['result'], true);
        $this->assertSame(0, $result['lanes']['external']['workers']);
        $this->assertSame(0, $result['lanes']['external']['workerSecondsPerHour']);
        $this->assertNull($result['lanes']['external']['jobOverheadMs']);
        $this->assertSame(['run' => 0, 'cancelled' => 50], $result['lanes']['external']['probes']);
        $this->assertSame(50, $this->probeCount($id, 'cancelled'));
        $this->assertGreaterThanOrEqual(1, $result['lanes']['agent']['workers']);
        $this->assertIsArray($result['lanes']['agent']['jobOverheadMs']);
    }

    /**
     * Under core pressure the start job ends the calibration as skipped and queues nothing.
     *
     * @return void
     */
    public function testACalibrationUnderPressureIsSkipped()
    {
        $id = $this->calibration();

        $this->runner(new PressureState([PressureState::REASON_DB_POOL => 'database connections 95 of 100']))
            ->drain(self::LANES);

        $row = $this->row($id);
        $this->assertSame(CalibrationStatus::SKIPPED, $row['status']);
        $this->assertNull($row['result']);
        $this->assertSame(0, $this->probeCount($id, null));
    }

    /**
     * Pressure that comes while the probes run skips the calibration at the next look and cancels the probes left.
     *
     * @return void
     */
    public function testPressureWhileTheProbesRunSkipsTheCalibrationAndCancelsTheProbes()
    {
        $id = $this->calibration();
        $this->runner()->drain(['internal']);

        $this->makeCollectDue($id);
        $this->runner(new PressureState([PressureState::REASON_WEB_P95 => 'web p95 900 ms above 500 ms for 130 s']))
            ->drain(['internal']);

        $this->assertSame(CalibrationStatus::SKIPPED, $this->row($id)['status']);
        $this->assertSame(150, $this->probeCount($id, 'cancelled'));
    }

    /**
     * A calibrate job that runs out of attempts marks its calibration failed; a calibration already ended stays.
     *
     * @return void
     */
    public function testAJobOutOfAttemptsFailsTheCalibration()
    {
        $id = $this->calibration();
        $this->db->execute('UPDATE capacity_calibrations SET status = ? WHERE id = ?', [CalibrationStatus::RUNNING, $id]);

        $this->calibrator()->fail($id);
        $this->assertSame(CalibrationStatus::FAILED, $this->row($id)['status']);

        $this->db->execute('UPDATE capacity_calibrations SET status = ? WHERE id = ?', [CalibrationStatus::DONE, $id]);
        $this->calibrator()->fail($id);
        $this->assertSame(CalibrationStatus::DONE, $this->row($id)['status']);
    }

    /**
     * A calibrate job with an unknown phase, or a collect job with no deadline, is refused without a retry.
     *
     * @return void
     */
    public function testAMalformedPayloadIsRefused()
    {
        $id = $this->calibration();
        foreach ([['phase' => 'other'], ['phase' => 'collect']] as $extra) {
            try {
                $this->calibrator()->run(['calibrationId' => $id] + $extra);
                $this->fail('The payload should be refused.');
            } catch (NonRetryableJobError $error) {
                $this->assertSame(CalibrationStatus::QUEUED, $this->row($id)['status']);
            }
        }
    }

    /**
     * The install task creates one queued calibration with its job when none is done or under way, and none while
     * one is queued, running or done; a skipped or failed one does not count.
     *
     * @return void
     */
    public function testTheInstallTaskCreatesACalibrationOnlyWhenNoneIsDone()
    {
        $this->hideOtherCalibrations();
        $task = new InstallCalibration($this->db, $this->calibrator());

        $first = $task->run();
        $this->assertIsString($first);
        $this->calibrations[] = $first;
        $row = $this->row($first);
        $this->assertSame(CalibrationStatus::QUEUED, $row['status']);
        $this->assertNull($row['createdUser']);
        $this->assertSame(1, (int) $this->db->fetchColumn(
            'SELECT count(*) FROM jobs WHERE "idempotencyKey" = ? AND status = \'queued\'',
            [CapacityCalibrationJob::KIND . ':' . $first]
        ));

        $this->assertNull($task->run(), 'one is queued');
        foreach ([CalibrationStatus::RUNNING, CalibrationStatus::DONE] as $status) {
            $this->db->execute('UPDATE capacity_calibrations SET status = ? WHERE id = ?', [$status, $first]);
            $this->assertNull($task->run(), 'one is ' . $status);
        }

        $this->db->execute('UPDATE capacity_calibrations SET status = ? WHERE id = ?', [CalibrationStatus::SKIPPED, $first]);
        $second = $task->run();
        $this->assertIsString($second);
        $this->calibrations[] = $second;
        $this->assertNotSame($first, $second);
    }

    /**
     * @param PressureState|null $pressure The core's state; never pressured when null
     * @return Worker A worker that drains the calibration's jobs
     */
    private function runner(?PressureState $pressure = null): Worker
    {
        $config = new RuntimeConfig();
        $logger = new Logger('test', ['local' => new StreamAdapter('php://memory')]);

        return new Worker(
            new PostgresJobQueue($this->control, $config),
            new PostgresJobQueue($this->db, $config),
            $this->db,
            new JobNotifications($this->control),
            new JobHandlers([
                new CapacityCalibrateHandler($this->calibrator($pressure)),
                new CapacityProbeHandler(),
            ]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, new JobFailurePolicy($config)),
            $logger,
            'test-capacity-worker'
        );
    }

    /**
     * @param PressureState|null $pressure
     * @return CapacityCalibrationJob On the shared `db`, with the test's clock and 200 benchmark writes
     */
    private function calibrator(?PressureState $pressure = null): CapacityCalibrationJob
    {
        $config = new RuntimeConfig();
        $core = null;
        if ($pressure !== null) {
            $core = $this->createMock(CorePressure::class);
            $core->method('state')->willReturn($pressure);
        }

        return new CapacityCalibrationJob(
            $this->db,
            new PostgresJobQueue($this->db, $config),
            new CapacityMeasurements($this->db, 200),
            $config,
            $core,
            function (): int {
                return $this->now;
            }
        );
    }

    /**
     * A queued calibration with its start job, as a request creates it.
     *
     * @return string
     */
    private function calibration(): string
    {
        $id = create_guid();
        $this->calibrations[] = $id;
        $now = gmdate('Y-m-d H:i:s');
        $this->db->begin();
        $this->db->execute(
            'INSERT INTO capacity_calibrations (id, status, "createdUser", "createdUserName", "dateCreated",'
            . ' "dateModified", deleted) VALUES (?, ?, ?, ?, ?, ?, false)',
            [$id, CalibrationStatus::QUEUED, 'api-test-user-0001', 'API Tester', $now, $now]
        );
        $this->calibrator()->queue($id);
        $this->db->commit();

        return $id;
    }

    /**
     * A live worker row running the lanes.
     *
     * @param string $lanes
     * @return void
     */
    private function worker(string $lanes): void
    {
        $id = create_guid();
        $this->workers[] = $id;
        $this->db->execute(
            'INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt") VALUES (?, ?, CAST(? AS int), ?,'
            . ' (now() AT TIME ZONE \'UTC\'), (now() AT TIME ZONE \'UTC\'))',
            [$id, 'capacity-test', 1, $lanes]
        );
    }

    /**
     * @param string $id
     * @return void
     */
    private function makeCollectDue(string $id): void
    {
        $this->db->execute(
            'UPDATE jobs SET "dueAt" = (now() AT TIME ZONE \'UTC\') - INTERVAL \'1 second\''
            . ' WHERE kind = ? AND status = \'queued\' AND payload::jsonb->>\'calibrationId\' = ?',
            [CapacityCalibrationJob::KIND, $id]
        );
    }

    /**
     * @param string $id
     * @param string|null $status Any when null
     * @return int
     */
    private function probeCount(string $id, ?string $status): int
    {
        return (int) $this->db->fetchColumn(
            'SELECT count(*) FROM jobs WHERE kind = ? AND payload::jsonb->>\'calibrationId\' = ?'
            . ' AND (CAST(? AS varchar) IS NULL OR status = ?)',
            [CapacityCalibrationJob::PROBE_KIND, $id, $status, $status]
        );
    }

    /**
     * @param string $id
     * @return array
     */
    private function row(string $id): array
    {
        return $this->db->fetchOne('SELECT * FROM capacity_calibrations WHERE id = ?', Enum::FETCH_ASSOC, [$id]);
    }

    /**
     * Hide the calibrations other tests left done or under way, so the install task sees an installation without one.
     *
     * @return void
     */
    private function hideOtherCalibrations(): void
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM capacity_calibrations WHERE deleted = false AND status IN (?, ?, ?)',
            Enum::FETCH_ASSOC,
            [CalibrationStatus::DONE, CalibrationStatus::QUEUED, CalibrationStatus::RUNNING]
        );
        foreach ($rows as $row) {
            $this->hidden[] = (string) $row['id'];
            $this->db->execute('UPDATE capacity_calibrations SET deleted = true WHERE id = ?', [$row['id']]);
        }
    }
}
