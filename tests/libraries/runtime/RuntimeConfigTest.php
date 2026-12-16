<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\RuntimeConfig;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RuntimeConfig and NewJob: the queue's limits and the checks a job passes before it is queued.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeConfigTest extends TestCase
{
    /**
     * With no configuration, the defaults of the design apply.
     *
     * @return void
     */
    public function testDefaults()
    {
        $config = new RuntimeConfig();

        $this->assertSame(['dispatcher', 'internal', 'external', 'agent', 'bulk'], $config->lanes());
        $this->assertSame(60, $config->leaseSeconds());
        $this->assertSame(10, $config->batchSize());
        $this->assertSame(1, $config->concurrencyCap('connection:42'));
        $this->assertSame(60, $config->timeBudgetSeconds('workflow.step'));
        $this->assertSame(25, $config->shutdownGraceSeconds());
        $this->assertSame(2, $config->workerConnections());
    }

    /**
     * The worker's grace period and connection limit are configurable; the limit is never below the two connections
     * a worker needs.
     *
     * @return void
     */
    public function testWorkerSettings()
    {
        $config = new RuntimeConfig(['shutdownGraceSeconds' => '40', 'workerConnections' => '5']);
        $this->assertSame(40, $config->shutdownGraceSeconds());
        $this->assertSame(5, $config->workerConnections());

        $config = new RuntimeConfig(['shutdownGraceSeconds' => 'soon', 'workerConnections' => 1]);
        $this->assertSame(25, $config->shutdownGraceSeconds());
        $this->assertSame(2, $config->workerConnections());
    }

    /**
     * The metrics store URL is empty (off) by default and kept without a trailing slash.
     *
     * @return void
     */
    public function testMetricsStoreUrl()
    {
        $this->assertSame('', (new RuntimeConfig())->metricsStoreUrl());
        $this->assertSame(
            'http://metrics-store.observability',
            (new RuntimeConfig(['metricsStoreUrl' => ' http://metrics-store.observability/ ']))->metricsStoreUrl()
        );
    }

    /**
     * The heartbeat's write interval and deadline default to 30 s and 2 min, and fall back when invalid.
     *
     * @return void
     */
    public function testHeartbeatSettings()
    {
        $config = new RuntimeConfig();
        $this->assertSame(30, $config->heartbeatIntervalSeconds());
        $this->assertSame(120, $config->heartbeatDeadlineSeconds());

        $config = new RuntimeConfig(['heartbeatIntervalSeconds' => '10', 'heartbeatDeadlineSeconds' => 300]);
        $this->assertSame(10, $config->heartbeatIntervalSeconds());
        $this->assertSame(300, $config->heartbeatDeadlineSeconds());

        $config = new RuntimeConfig(['heartbeatIntervalSeconds' => 0, 'heartbeatDeadlineSeconds' => 'x']);
        $this->assertSame(30, $config->heartbeatIntervalSeconds());
        $this->assertSame(120, $config->heartbeatDeadlineSeconds());

        $config = new RuntimeConfig(['heartbeatIntervalSeconds' => 300, 'heartbeatDeadlineSeconds' => 120]);
        $this->assertSame(600, $config->heartbeatDeadlineSeconds());
    }

    /**
     * The interactive lane is reserved: nothing is queued on it yet, nor on an unknown lane.
     *
     * @return void
     */
    public function testReservedAndUnknownLanesAreNotOpen()
    {
        $config = new RuntimeConfig(['lanes' => ['internal', 'interactive'], 'reservedLanes' => ['interactive']]);

        $this->assertTrue($config->isOpenLane('internal'));
        $this->assertFalse($config->isOpenLane('interactive'));
        $this->assertFalse($config->isOpenLane('bulk'));
    }

    /**
     * The longest matching prefix decides a key's cap; other keys get the default.
     *
     * @return void
     */
    public function testConcurrencyCapByLongestPrefix()
    {
        $config = new RuntimeConfig([
            'concurrencyCaps' => ['connection:' => 4, 'connection:github:' => 2],
            'defaultConcurrencyCap' => 3,
        ]);

        $this->assertSame(2, $config->concurrencyCap('connection:github:7'));
        $this->assertSame(4, $config->concurrencyCap('connection:jira:7'));
        $this->assertSame(3, $config->concurrencyCap('entity:issue:1'));
        $this->assertSame(['connection:github:', 'connection:'], array_keys($config->concurrencyCaps()));
    }

    /**
     * Values that are not positive whole numbers fall back to the defaults, and are dropped from the maps.
     *
     * @return void
     */
    public function testBadValuesFallBackToDefaults()
    {
        $config = new RuntimeConfig([
            'leaseSeconds' => 0,
            'batchSize' => 'many',
            'concurrencyCaps' => ['a:' => -1, '' => 3, 'b:' => '2'],
            'timeBudgets' => ['integration.poll' => 120, 'timer.fire' => 'x'],
        ]);

        $this->assertSame(60, $config->leaseSeconds());
        $this->assertSame(10, $config->batchSize());
        $this->assertSame(['b:' => 2], $config->concurrencyCaps());
        $this->assertSame(120, $config->timeBudgetSeconds('integration.poll'));
        $this->assertSame(60, $config->timeBudgetSeconds('timer.fire'));
    }

    /**
     * The retry settings default to the design's numbers; a kind's overrides apply over the configured values, and
     * bad values fall back to the defaults.
     *
     * @return void
     */
    public function testRetrySettingsByKind()
    {
        $defaults = (new RuntimeConfig())->retry('workflow.step');
        $this->assertSame(2, $defaults->baseSeconds());
        $this->assertSame(2.0, $defaults->factor());
        $this->assertSame(900, $defaults->maxBackoffSeconds());
        $this->assertSame(8, $defaults->maxAttempts());
        $this->assertSame(86400, $defaults->windowSeconds());

        $config = new RuntimeConfig(['retry' => [
            'maxAttempts' => 5,
            'windowSeconds' => 3600,
            'factor' => 0.5,
            'byKind' => [
                'integration.poll' => ['maxAttempts' => 3, 'factor' => '1.5'],
                'agent.step' => 'not a map',
                'agent.run' => ['maxAttempts' => 0, 'windowSeconds' => 'abc'],
            ],
        ]]);
        $this->assertSame(5, $config->retry('workflow.step')->maxAttempts());
        $this->assertSame(2.0, $config->retry('workflow.step')->factor(), 'a factor below 1 falls back');
        $this->assertSame(3, $config->retry('integration.poll')->maxAttempts());
        $this->assertSame(1.5, $config->retry('integration.poll')->factor());
        $this->assertSame(3600, $config->retry('integration.poll')->windowSeconds());
        $this->assertSame(5, $config->retry('agent.step')->maxAttempts());
        $this->assertSame(5, $config->retry('agent.run')->maxAttempts(), 'an invalid override keeps the configured value');
        $this->assertSame(3600, $config->retry('agent.run')->windowSeconds());
    }

    /**
     * The backoff ceiling grows by the factor from the base and stops at the maximum.
     *
     * @return void
     */
    public function testBackoffCeiling()
    {
        $settings = (new RuntimeConfig())->retry('workflow.step');

        $this->assertSame(2.0, $settings->backoffCeilingSeconds(1));
        $this->assertSame(16.0, $settings->backoffCeilingSeconds(4));
        $this->assertSame(900.0, $settings->backoffCeilingSeconds(10));
        $this->assertSame(900.0, $settings->backoffCeilingSeconds(PHP_INT_MAX));
    }

    /**
     * A job keeps its options, with a due time in UTC.
     *
     * @return void
     */
    public function testNewJobKeepsItsOptions()
    {
        $job = new NewJob('internal', 'workflow.step', ['runId' => 'r1'], [
            'priority' => 5,
            'dueAt' => new \DateTimeImmutable('2026-12-13 17:00:00', new \DateTimeZone('Asia/Karachi')),
            'idempotencyKey' => 'r1:1',
            'concurrencyKey' => '',
            'maxAttempts' => 3,
        ]);

        $this->assertSame('{"runId":"r1"}', $job->payload());
        $this->assertSame(5, $job->priority());
        $this->assertSame('2026-12-13 12:00:00', $job->dueAt());
        $this->assertSame('r1:1', $job->idempotencyKey());
        $this->assertNull($job->concurrencyKey());
        $this->assertSame(3, $job->maxAttempts());
        $this->assertNull((new NewJob('internal', 'timer.fire'))->dueAt());
        $this->assertNull((new NewJob('internal', 'timer.fire'))->maxAttempts(), 'the kind\'s maxAttempts applies');
        $this->assertFalse((new NewJob('internal', 'timer.fire'))->expected(), 'only a timer asked to be is checked');
        $this->assertTrue((new NewJob('internal', 'timer.fire', [], ['expected' => true]))->expected());
    }

    /**
     * The overdue view's graces (Clock D-003): 60 s each by default; configured positive values are kept and the rest
     * fall back to the default.
     *
     * @return void
     */
    public function testOverdueGraces()
    {
        $defaults = new RuntimeConfig();
        $this->assertSame(
            [60, 60, 60],
            [
                $defaults->overdueTimerGraceSeconds(),
                $defaults->overdueScheduleGraceSeconds(),
                $defaults->overdueLeaseGraceSeconds(),
            ]
        );

        $set = new RuntimeConfig(['overdue' => [
            'timerGraceSeconds' => 30,
            'scheduleGraceSeconds' => '90',
            'leaseGraceSeconds' => 0,
        ]]);
        $this->assertSame(
            [30, 90, 60],
            [$set->overdueTimerGraceSeconds(), $set->overdueScheduleGraceSeconds(), $set->overdueLeaseGraceSeconds()]
        );
    }

    /**
     * The schedules' default misfire policy and fire_all cap (Clock D-002): configured values are kept; an unknown
     * policy or a cap that is not positive falls back to fire_once and 100.
     *
     * @return void
     */
    public function testScheduleMisfireSettings()
    {
        $defaults = new RuntimeConfig();
        $this->assertSame(['fire_once', 100], [$defaults->misfirePolicy(), $defaults->misfireFireAllMax()]);

        $set = new RuntimeConfig(['schedules' => ['misfirePolicy' => 'fire_all', 'fireAllMax' => 5]]);
        $this->assertSame(['fire_all', 5], [$set->misfirePolicy(), $set->misfireFireAllMax()]);

        $bad = new RuntimeConfig(['schedules' => ['misfirePolicy' => 'later', 'fireAllMax' => 0]]);
        $this->assertSame(['fire_once', 100], [$bad->misfirePolicy(), $bad->misfireFireAllMax()]);
    }

    /**
     * Bad jobs are refused before they reach the database.
     *
     * @dataProvider badJobs
     * @param array $arguments
     * @return void
     */
    public function testNewJobRefusesBadValues(array $arguments)
    {
        $this->expectException(\InvalidArgumentException::class);
        new NewJob(...$arguments);
    }

    /**
     * @return array[]
     */
    public static function badJobs(): array
    {
        return [
            'no lane' => [['', 'timer.fire']],
            'no kind' => [['internal', '']],
            'unknown option' => [['internal', 'timer.fire', [], ['colour' => 'red']]],
            'negative priority' => [['internal', 'timer.fire', [], ['priority' => -1]]],
            'no attempts' => [['internal', 'timer.fire', [], ['maxAttempts' => 0]]],
            'expected as text' => [['internal', 'timer.fire', [], ['expected' => 'yes']]],
            'due as text' => [['internal', 'timer.fire', [], ['dueAt' => '2026-12-13']]],
            'key too long' => [['internal', 'timer.fire', [], ['idempotencyKey' => str_repeat('k', 256)]]],
            'payload not JSON' => [['internal', 'timer.fire', ['bad' => "\xB1\x31"]]],
        ];
    }
}
