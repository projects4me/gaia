<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Capacity;

use Gaia\Libraries\Capacity\CostProfiler;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the nightly cost profiles (Runtime D-018) on the test database. Rows are dated in the year
 * 2000 and the profiler runs "now" in June 2000. The profiler replaces the whole table, so each test starts by
 * clearing it and the rows the test made are removed afterwards.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CostProfilerTest extends TestCase
{
    private const NOW = '2000-06-01 12:30:00';

    private const KIND_A = 'zz_test_kind_a';

    private const KIND_B = 'zz_test_kind_b';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $connectionId;

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->cleanUp();
        $this->connectionId = create_guid();
        $this->db->execute(
            'INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, status,'
            . ' "failureStreak", "circuitState", "circuitOpenings", "createdUser", "createdUserName",'
            . ' "modifiedUser", "modifiedUserName", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, \'zzconn\', \'1\', \'test\', \'active\', 0, \'closed\', 0, \'u\', \'u\', \'u\','
            . ' \'u\', ?, ?, false)',
            [$this->connectionId, create_guid(), self::NOW, self::NOW]
        );
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testStepsOfTwoKindsAndDeliveriesOfOneOperationGiveTheirPercentiles()
    {
        foreach ([10, 20, 30, 40, 50] as $i => $ms) {
            $this->step(self::KIND_A, '2000-05-30 10:00:00', $ms, $i, 2 * $ms, 100 * $ms);
        }
        foreach ([100, 200, 300, 400, 500, 600] as $ms) {
            $this->step(self::KIND_B, '2000-05-31 10:00:00', $ms, 1, 0, 10);
        }
        foreach ([100, 200, 300, 400, 500] as $ms) {
            $this->delivery('send', '2000-05-31 11:00:00', $ms);
        }

        $written = (new CostProfiler($this->db))->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame(3, $written);
        $this->assertSame([
            'node|' . self::KIND_A . '|5|30|48|2|3.8|60|96|3000|4800',
            'node|' . self::KIND_B . '|6|350|575|1|1|0|0|10|10',
            'operation|zzconn:send|5|300|480||||||',
        ], $this->profiles());
    }

    public function testASubjectWithTooFewSamplesAndOldRowsAreLeftOut()
    {
        foreach ([1, 2, 3, 4] as $ms) {
            $this->step(self::KIND_A, '2000-05-31 10:00:00', $ms, 0, 0, 0);
        }
        // Five samples, but only four inside the window.
        foreach ([1, 2, 3, 4] as $ms) {
            $this->step(self::KIND_B, '2000-05-31 10:00:00', $ms, 0, 0, 0);
        }
        $this->step(self::KIND_B, '2000-05-20 10:00:00', 99, 0, 0, 0);
        $this->delivery('send', '2000-05-31 11:00:00', 100);

        $written = (new CostProfiler($this->db))->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame(0, $written);
        $this->assertSame([], $this->profiles());
    }

    public function testDeletedStepsAreLeftOut()
    {
        foreach ([1, 2, 3, 4] as $ms) {
            $this->step(self::KIND_A, '2000-05-31 10:00:00', $ms, 0, 0, 0);
        }
        $this->step(self::KIND_A, '2000-05-31 10:00:00', 5, 0, 0, 0);
        $this->db->execute('UPDATE workflow_run_steps SET deleted = true WHERE kind = ? AND "durationMs" = 5', [self::KIND_A]);

        $written = (new CostProfiler($this->db))->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame(0, $written);
    }

    public function testALongOperationKeyIsWritten()
    {
        $operation = str_repeat('o', 100);
        foreach ([1, 2, 3, 4, 5] as $ms) {
            $this->delivery($operation, '2000-05-31 11:00:00', $ms);
        }

        $written = (new CostProfiler($this->db))->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame(1, $written);
    }

    public function testARerunReplacesTheRows()
    {
        foreach ([10, 20, 30, 40, 50] as $ms) {
            $this->step(self::KIND_A, '2000-05-31 10:00:00', $ms, 0, 0, 0);
        }
        $profiler = new CostProfiler($this->db);
        $profiler->run(new \DateTimeImmutable(self::NOW));
        $this->step(self::KIND_A, '2000-05-31 11:00:00', 1000, 0, 0, 0);
        $profiler->run(new \DateTimeImmutable(self::NOW));

        $rows = $this->profiles();
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('node|' . self::KIND_A . '|6|35|', $rows[0]);
    }

    /**
     * @return string[] The test's profiles as type|key|samples|p50 duration|p95 duration|p50/p95 dbWrites|p50/p95
     *                  externalMs|p50/p95 payloadBytes.
     */
    private function profiles(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM cost_profiles WHERE "subjectKey" LIKE \'zz%\' ORDER BY "subjectType", "subjectKey"',
            \Phalcon\Db\Enum::FETCH_ASSOC
        );

        return array_map(function ($row) {
            $number = function ($value) {
                return $value === null ? '' : (string) round((float) $value, 2) + 0;
            };
            $this->assertSame(CostProfiler::WINDOW_DAYS, (int) $row['windowDays']);

            return implode('|', [
                $row['subjectType'], $row['subjectKey'], $row['sampleCount'],
                $number($row['p50DurationMs']), $number($row['p95DurationMs']),
                $number($row['p50DbWrites']), $number($row['p95DbWrites']),
                $number($row['p50ExternalMs']), $number($row['p95ExternalMs']),
                $number($row['p50PayloadBytes']), $number($row['p95PayloadBytes']),
            ]);
        }, $rows);
    }

    private function step(string $kind, string $finishedAt, int $ms, int $writes, int $externalMs, int $bytes): void
    {
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status, "startedAt",'
            . ' "finishedAt", "durationMs", "dbWrites", "externalMs", "payloadBytes", deleted)'
            . ' VALUES (?, ?, 0, ?, \'action\', ?, \'completed\', ?, ?, ?, ?, ?, ?, false)',
            [create_guid(), create_guid(), create_guid(), $kind, $finishedAt, $finishedAt, $ms, $writes, $externalMs, $bytes]
        );
    }

    private function delivery(string $operation, string $createdAt, int $ms): void
    {
        $this->db->execute(
            'INSERT INTO integration_deliveries (id, "connectionId", "jobId", attempt, operation, outcome,'
            . ' "durationMs", "createdAt") VALUES (?, ?, ?, 1, ?, \'succeeded\', ?, ?)',
            [create_guid(), $this->connectionId, create_guid(), $operation, $ms, $createdAt]
        );
    }

    private function cleanUp(): void
    {
        $this->db->execute('DELETE FROM cost_profiles');
        // The profiler reads every finished step and delivery after its window start, so rows the api suites left in
        // the test database would be counted too: start from none.
        $this->db->execute('DELETE FROM workflow_run_steps');
        $this->db->execute('DELETE FROM integration_deliveries');
        $this->db->execute('DELETE FROM integration_connections WHERE "connectorKey" = \'zzconn\'');
    }
}
