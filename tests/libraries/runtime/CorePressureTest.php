<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\Libraries\Runtime\CoreLoadReader;
use Gaia\Libraries\Runtime\CorePressure;
use Gaia\Libraries\Runtime\MetricsStoreGateway;
use Gaia\Libraries\Runtime\PressureState;
use Gaia\Libraries\Telemetry\ProtectionLog;
use Gaia\Tests\Libraries\Limits\FakeSystemLimitValues;
use PHPUnit\Framework\TestCase;

/**
 * Core pressure signals (Reliability §4.3) with a fake gateway and fake database readings: the web p95 counts only
 * when above its target for 2 minutes, an unavailable signal stays normal, the database pool and the queue ceiling
 * thresholds come from the system limits, and the state is sampled at most every 30 s.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CorePressureTest extends TestCase
{
    /**
     * @var float|null The web p95 the fake gateway returns next
     */
    private $p95;

    /**
     * @var array|null The connections the fake reader returns
     */
    private $connections;

    /**
     * @var int|null The queued jobs the fake reader returns
     */
    private $queued;

    /**
     * @var float
     */
    private $now = 1000.0;

    /**
     * @var int
     */
    private $gatewayReads = 0;

    protected function setUp(): void
    {
        SystemLimitValues::forget();
    }

    protected function tearDown(): void
    {
        SystemLimitValues::forget();
    }

    private function pressure(array $settings = [], ?ProtectionLog $log = null): CorePressure
    {
        $gateway = $this->createMock(MetricsStoreGateway::class);
        $gateway->method('webP95Ms')->willReturnCallback(function () {
            $this->gatewayReads++;

            return $this->p95;
        });
        $load = $this->createMock(CoreLoadReader::class);
        $load->method('connections')->willReturnCallback(function () {
            return $this->connections;
        });
        $load->method('queuedJobs')->willReturnCallback(function () {
            return $this->queued;
        });
        // The Settings values are cached per process; each resolver here starts from its own rows.
        SystemLimitValues::forget();
        $limits = new LimitResolver(LimitCatalog::fromConfig([]), new FakeSystemLimitValues($settings));

        return new CorePressure($gateway, $load, $limits, function (): float {
            return $this->now;
        }, $log);
    }

    /**
     * Samples every 30 s from now, with the web p95 given, and returns the last state.
     */
    private function sampleFor(CorePressure $pressure, int $seconds, ?float $p95): PressureState
    {
        $this->p95 = $p95;
        $state = $pressure->state();
        for ($elapsed = CorePressure::SAMPLE_SECONDS; $elapsed <= $seconds; $elapsed += CorePressure::SAMPLE_SECONDS) {
            $this->now += CorePressure::SAMPLE_SECONDS;
            $state = $pressure->state();
        }

        return $state;
    }

    public function testBackpressureLinesFollowTheStateAndOffIsWrittenOnce(): void
    {
        $lines = [];
        $log = $this->createMock(ProtectionLog::class);
        $log->method('backpressure')->willReturnCallback(function ($state, $level, $reasons) use (&$lines) {
            $lines[] = [$state, $level, $reasons];
        });
        $this->connections = ['inUse' => 10, 'max' => 100];
        $this->queued = 5;
        $pressure = $this->pressure([], $log);

        $this->sampleFor($pressure, 90, 200.0);
        $this->assertSame([], $lines, 'a normal core writes no line');

        $this->sampleFor($pressure, 150, 1500.0);
        $this->assertNotSame([], $lines);
        $this->assertSame(['on', 'pressured', ['webP95']], $lines[0]);

        $lines = [];
        $this->sampleFor($pressure, 90, 200.0);
        $this->assertSame([['off', 'normal', []]], $lines);
    }

    public function testAllQuietIsNormal(): void
    {
        $this->connections = ['inUse' => 10, 'max' => 100];
        $this->queued = 5;

        $state = $this->sampleFor($this->pressure(), 300, 200.0);

        $this->assertSame(PressureState::NORMAL, $state->level());
        $this->assertSame([], $state->reasons());
        $this->assertFalse($state->isUnderPressure());
    }

    public function testP95AboveTargetForUnderTwoMinutesStaysNormal(): void
    {
        $state = $this->sampleFor($this->pressure(), 90, 1500.0);

        $this->assertSame(PressureState::NORMAL, $state->level());
    }

    public function testP95AboveTargetForTwoMinutesIsPressured(): void
    {
        $state = $this->sampleFor($this->pressure(), 120, 1500.0);

        $this->assertSame(PressureState::PRESSURED, $state->level());
        $this->assertTrue($state->isUnderPressure());
        $this->assertFalse($state->isAtCeiling());
        $this->assertSame(
            'web p95 1500 ms above 1000 ms for 120 s',
            $state->reasons()[PressureState::REASON_WEB_P95]
        );
    }

    public function testP95TargetComesFromTheSystemLimits(): void
    {
        $state = $this->sampleFor($this->pressure(['backpressure.webP95Ms' => '2000']), 120, 1500.0);

        $this->assertSame(PressureState::NORMAL, $state->level());
    }

    public function testAP95BackUnderTargetStartsTheTwoMinutesOver(): void
    {
        $pressure = $this->pressure();
        $this->sampleFor($pressure, 90, 1500.0);
        $this->now += CorePressure::SAMPLE_SECONDS;
        $this->sampleFor($pressure, 0, 800.0);
        $this->now += CorePressure::SAMPLE_SECONDS;

        $this->assertSame(PressureState::NORMAL, $this->sampleFor($pressure, 90, 1500.0)->level());
        $this->now += CorePressure::SAMPLE_SECONDS;
        $this->assertSame(PressureState::PRESSURED, $this->sampleFor($pressure, 0, 1500.0)->level());
    }

    public function testUnavailableP95StaysNormalAndStartsOver(): void
    {
        $pressure = $this->pressure();
        $this->assertSame(PressureState::NORMAL, $this->sampleFor($pressure, 300, null)->level());

        $this->now += CorePressure::SAMPLE_SECONDS;
        $this->sampleFor($pressure, 90, 1500.0);
        $this->now += CorePressure::SAMPLE_SECONDS;
        $this->sampleFor($pressure, 0, null);
        $this->now += CorePressure::SAMPLE_SECONDS;

        $this->assertSame(PressureState::NORMAL, $this->sampleFor($pressure, 90, 1500.0)->level());
    }

    public function testDatabasePoolAtThresholdIsPressured(): void
    {
        $this->connections = ['inUse' => 79, 'max' => 100];
        $this->assertSame(PressureState::NORMAL, $this->pressure()->state()->level());

        $this->connections = ['inUse' => 80, 'max' => 100];
        $state = $this->pressure()->state();
        $this->assertSame(PressureState::PRESSURED, $state->level());
        $this->assertSame(
            'database connections 80 of 100, at or above 80 %',
            $state->reasons()[PressureState::REASON_DB_POOL]
        );

        $this->connections = ['inUse' => 80, 'max' => 100];
        $this->assertSame(
            PressureState::NORMAL,
            $this->pressure(['backpressure.dbPoolPercent' => '90'])->state()->level()
        );
    }

    public function testUnreadableDatabasePoolStaysNormal(): void
    {
        $this->connections = null;
        $this->assertSame(PressureState::NORMAL, $this->pressure()->state()->level());

        $this->connections = ['inUse' => 3, 'max' => 0];
        $this->assertSame(PressureState::NORMAL, $this->pressure()->state()->level());
    }

    public function testQueueAtCeilingIsCeiling(): void
    {
        $this->queued = 49999;
        $this->assertSame(PressureState::NORMAL, $this->pressure()->state()->level());

        $this->queued = 50000;
        $this->connections = ['inUse' => 90, 'max' => 100];
        $state = $this->pressure()->state();
        $this->assertSame(PressureState::CEILING, $state->level());
        $this->assertTrue($state->isAtCeiling());
        $this->assertTrue($state->isUnderPressure());
        $this->assertSame(
            [PressureState::REASON_DB_POOL, PressureState::REASON_QUEUE_CEILING],
            array_keys($state->reasons())
        );

        $this->queued = 50000;
        $this->connections = null;
        $this->assertSame(PressureState::NORMAL, $this->pressure(['queue.ceiling' => '60000'])->state()->level());
    }

    public function testUncountableQueueStaysNormal(): void
    {
        $this->queued = null;

        $this->assertSame(PressureState::NORMAL, $this->pressure()->state()->level());
    }

    public function testSamplesAtMostEveryThirtySeconds(): void
    {
        $pressure = $this->pressure();
        $this->queued = 10;
        $pressure->state();
        $this->queued = 50000;
        $this->now += CorePressure::SAMPLE_SECONDS - 1;

        $this->assertSame(PressureState::NORMAL, $pressure->state()->level());
        $this->assertSame(1, $this->gatewayReads);

        $this->now += 1;
        $this->assertSame(PressureState::CEILING, $pressure->state()->level());
        $this->assertSame(2, $this->gatewayReads);
    }

    public function testAGapInSamplingStartsTheTwoMinutesOver(): void
    {
        $pressure = $this->pressure();
        $this->p95 = 1500.0;
        $pressure->state();
        $this->now += 600;

        $this->assertSame(PressureState::NORMAL, $pressure->state()->level());

        $this->assertSame(PressureState::PRESSURED, $this->sampleFor($pressure, 120, 1500.0)->level());
    }

    public function testUnreadableLimitsStayNormal(): void
    {
        $gateway = $this->createMock(MetricsStoreGateway::class);
        $gateway->method('webP95Ms')->willReturn(5000.0);
        $load = $this->createMock(CoreLoadReader::class);
        $load->method('connections')->willReturn(['inUse' => 100, 'max' => 100]);
        $load->method('queuedJobs')->willReturn(1000000);
        $limits = $this->createMock(LimitResolver::class);
        $limits->method('effective')->willThrowException(new \RuntimeException('database down'));
        $pressure = new CorePressure($gateway, $load, $limits, function (): float {
            return $this->now;
        });

        $this->assertSame(PressureState::NORMAL, $pressure->state()->level());
        $this->now += CorePressure::SUSTAIN_SECONDS;
        $this->assertSame(PressureState::NORMAL, $pressure->state()->level());
    }

    public function testCeilingWinsOverPressureAndKeepsEveryReason(): void
    {
        $this->connections = ['inUse' => 100, 'max' => 100];
        $this->queued = 1000000;

        $state = $this->sampleFor($this->pressure(), 120, 1500.0);

        $this->assertSame(PressureState::CEILING, $state->level());
        $this->assertSame(
            [PressureState::REASON_WEB_P95, PressureState::REASON_DB_POOL, PressureState::REASON_QUEUE_CEILING],
            array_keys($state->reasons())
        );
    }
}
