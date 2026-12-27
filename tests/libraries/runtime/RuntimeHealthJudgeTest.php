<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\RuntimeHealthJudge;
use Gaia\Libraries\Runtime\RuntimeHealthSource;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RuntimeHealthJudge (Runtime D-020): stale or missing reports, Docker down, Gaia unreachable, load
 * above the maximum per cpu and a suite already running for the repository.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeHealthJudgeTest extends TestCase
{
    public function testAFreshReportOfACalmMachineIsHealthyAndCalm(): void
    {
        $judge = $this->judge([]);

        $this->assertTrue($judge->isHealthy('rt'));
        $this->assertTrue($judge->isCalm('rt', 'gaia'));
    }

    public function testARuntimeThatNeverReportedIsUnhealthy(): void
    {
        $judge = $this->judge(null);

        $this->assertFalse($judge->isHealthy('rt'));
        $this->assertFalse($judge->isCalm('rt', 'gaia'));
    }

    public function testAReportOlderThanTheStaleSecondsIsUnhealthy(): void
    {
        $this->assertTrue($this->judge(['ageSeconds' => 180.0])->isHealthy('rt'));
        $this->assertFalse($this->judge(['ageSeconds' => 180.5])->isHealthy('rt'));
        $this->assertFalse($this->judge(['ageSeconds' => 600.0])->isCalm('rt', 'gaia'));
    }

    public function testDockerDownIsUnhealthy(): void
    {
        $judge = $this->judge(['dockerHealthy' => false]);

        $this->assertFalse($judge->isHealthy('rt'));
        $this->assertFalse($judge->isCalm('rt', 'gaia'));
    }

    public function testGaiaUnreachableFromTheMachineIsUnhealthy(): void
    {
        $this->assertFalse($this->judge(['gaiaReachable' => false])->isHealthy('rt'));
    }

    public function testLoadAboveTheMaximumPerCpuIsNotCalmButStillHealthy(): void
    {
        $judge = $this->judge(['load1' => 3.3, 'cpuCount' => 4]);

        $this->assertTrue($judge->isHealthy('rt'));
        $this->assertFalse($judge->isCalm('rt', 'gaia'));
        $this->assertTrue($this->judge(['load1' => 3.2, 'cpuCount' => 4])->isCalm('rt', 'gaia'));
    }

    public function testASuiteRunningForTheRepoIsNotCalmButAnotherRepoIs(): void
    {
        $judge = $this->judge(['runningSuites' => ['gaia']]);

        $this->assertFalse($judge->isCalm('rt', 'gaia'));
        $this->assertTrue($judge->isCalm('rt', 'prometheus'));
        $this->assertTrue($judge->isHealthy('rt'));
    }

    /**
     * @param  array|null $report changes to a calm, fresh report; null for a runtime that never reported
     * @return RuntimeHealthJudge with 0.8 load per cpu and 180 stale seconds
     */
    private function judge(?array $report): RuntimeHealthJudge
    {
        $row = $report === null ? null : $report + [
            'dockerHealthy' => true,
            'load1' => 0.5,
            'cpuCount' => 4,
            'memAvailablePercent' => 60.0,
            'runningSuites' => [],
            'gaiaReachable' => true,
            'ageSeconds' => 20.0,
        ];
        $source = new class ($row) implements RuntimeHealthSource {
            private $row;

            public function __construct($row)
            {
                $this->row = $row;
            }

            public function latest(string $runtimeId): ?array
            {
                return $this->row;
            }
        };

        return new RuntimeHealthJudge($source, 0.8, 180);
    }
}
