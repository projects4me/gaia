<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Retention;

use Gaia\Libraries\Retention\RetentionBatchScope;
use Gaia\Libraries\Retention\RetentionCleanup;
use Gaia\Libraries\Retention\RetentionScopeBroken;
use Gaia\Libraries\Retention\RetentionSettings;
use Gaia\Libraries\Retention\RetentionTarget;
use Gaia\Libraries\Runtime\Handlers\RetentionCleanupHandler;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Logger\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the retention runner (PP-007, Runtime D-011): batching, the time budget, a failing target and the
 * log line.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionCleanupTest extends TestCase
{
    /**
     * @var float The fake clock, in seconds.
     */
    private $now = 0.0;

    public function testATargetIsCleanedBatchByBatchUntilABatchComesBackShort()
    {
        $target = $this->target('jobsSucceeded', 7, [3, 3, 1]);

        $result = $this->cleanup([$target], 3)->run(new \DateTimeImmutable('2026-12-15 10:00:00'));

        $this->assertSame(['jobsSucceeded' => 7], $result['removed']);
        $this->assertCount(3, $target->calls);
        $this->assertSame([], $result['failed']);
        $this->assertFalse($result['stopped']);
    }

    public function testTheCutoffIsNowMinusTheTargetsPeriodInUtcAndTheBatchSizeIsTheLimit()
    {
        $target = $this->target('jobsDead', 30, [0]);

        $this->cleanup([$target], 50)->run(new \DateTimeImmutable('2026-12-15 12:00:00', new \DateTimeZone('+02:00')));

        $this->assertSame('2026-11-15 10:00:00', $target->calls[0][0]->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $target->calls[0][0]->getTimezone()->getName());
        $this->assertSame(50, $target->calls[0][1]);
    }

    public function testASpentTimeBudgetStopsTheRunAndLeavesTheRestForTheNextOne()
    {
        $target = $this->target('jobsSucceeded', 7, [2, 2, 2, 2], 40.0);

        $result = $this->cleanup([$target], 2, 100)->run(new \DateTimeImmutable());

        $this->assertCount(3, $target->calls, 'The budget is spent at 120 s, after the third batch.');
        $this->assertSame(['jobsSucceeded' => 6], $result['removed']);
        $this->assertTrue($result['stopped']);
    }

    public function testATargetPastItsShareOfTheBudgetLeavesTheRestToTheTargetsAfterIt()
    {
        $first = $this->target('jobsSucceeded', 7, [2, 2, 2, 2], 40.0);
        $second = $this->target('outboxDispatched', 7, [1]);

        $result = $this->cleanup([$first, $second], 2, 100)->run(new \DateTimeImmutable());

        $this->assertCount(2, $first->calls, 'Its share is 50 s of the 100 s budget; the second batch ends at 80 s.');
        $this->assertCount(1, $second->calls);
        $this->assertSame(['jobsSucceeded' => 4, 'outboxDispatched' => 1], $result['removed']);
        $this->assertFalse($result['stopped']);
    }

    public function testABudgetSpentByAShortBatchStopsTheRunBeforeTheNextTarget()
    {
        $first = $this->target('jobsSucceeded', 7, [1], 120.0);
        $second = $this->target('outboxDispatched', 7, [1]);

        $result = $this->cleanup([$first, $second], 2, 100)->run(new \DateTimeImmutable());

        $this->assertSame([], $second->calls);
        $this->assertTrue($result['stopped']);
    }

    public function testTheCallerIsAskedBeforeTheNextTargetToo()
    {
        $first = $this->target('jobsSucceeded', 7, [1]);
        $second = $this->target('outboxDispatched', 7, [1]);

        $result = $this->cleanup([$first, $second], 2)->run(new \DateTimeImmutable(), function () {
            return false;
        });

        $this->assertCount(1, $first->calls, 'The run\'s first batch is not asked about.');
        $this->assertSame([], $second->calls);
        $this->assertTrue($result['stopped']);
    }

    public function testTheCallerCanStopTheRunBetweenBatches()
    {
        $target = $this->target('jobsSucceeded', 7, [2, 2, 2]);
        $asked = 0;

        $result = $this->cleanup([$target], 2)->run(new \DateTimeImmutable(), function () use (&$asked) {
            return ++$asked < 2;
        });

        $this->assertCount(2, $target->calls);
        $this->assertTrue($result['stopped']);
    }

    public function testAFailingTargetIsLoggedAndTheOthersStillRun()
    {
        $failing = $this->target('jobsDead', 30, [new \RuntimeException('relation is gone')]);
        $next = $this->target('workersStopped', 7, [4]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('retention target failed', ['target' => 'jobsDead', 'error' => 'relation is gone']);

        $result = $this->cleanup([$failing, $next], 10, 120, $logger)->run(new \DateTimeImmutable());

        $this->assertSame(['jobsDead' => 0, 'workersStopped' => 4], $result['removed']);
        $this->assertSame(['jobsDead' => 'relation is gone'], $result['failed']);
    }

    public function testAScopeThatCannotRollBackFailsTheRunInsteadOfGoingOn()
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('isUnderTransaction')->willReturn(true);
        $db->method('execute')->willReturnCallback(function (string $sql) {
            if (strpos($sql, 'ROLLBACK') === 0) {
                throw new \RuntimeException('current transaction is aborted');
            }

            return true;
        });
        $failing = $this->target('jobsDead', 30, [new \RuntimeException('lock timeout')]);
        $next = $this->target('workersStopped', 7, [4]);
        $settings = new RetentionSettings(['batchSize' => 10, 'timeBudgetSeconds' => 120]);
        $cleanup = new RetentionCleanup([$failing, $next], $settings, new RetentionBatchScope($db));

        try {
            $cleanup->run(new \DateTimeImmutable());
            $this->fail('A broken scope must fail the run.');
        } catch (RetentionScopeBroken $broken) {
            $this->assertSame('lock timeout', $broken->getPrevious()->getMessage());
        }
        $this->assertSame([], $next->calls);
    }

    public function testEachRunLogsOneLineWithTheRowsRemovedByTargetAndTheDuration()
    {
        $target = $this->target('outboxDispatched', 7, [5], 1.5);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('retention.cleanup', [
            'removed' => ['outboxDispatched' => 5],
            'failed' => [],
            'stopped' => false,
            'duration_ms' => 1500,
        ]);

        $result = $this->cleanup([$target], 10, 120, $logger)->run(new \DateTimeImmutable());

        $this->assertSame(1500, $result['durationMs']);
    }

    public function testSettingsFallBackToTheirDefaults()
    {
        $settings = new RetentionSettings(['batchSize' => 'x', 'periods' => ['jobsDead' => 0, 'jobsSucceeded' => '3']]);

        $this->assertSame(1000, $settings->batchSize());
        $this->assertSame(120, $settings->timeBudgetSeconds());
        $this->assertSame(30, $settings->periodDays('jobsDead', 30));
        $this->assertSame(3, $settings->periodDays('jobsSucceeded', 7));
    }

    public function testTheHandlerRunsTheRetentionCleanupKind()
    {
        $this->assertSame('retention.cleanup', (new RetentionCleanupHandler())->kind());
    }

    /**
     * @param  RetentionTarget[]    $targets
     * @param  int                  $batchSize
     * @param  int                  $budget
     * @param  LoggerInterface|null $logger
     * @return RetentionCleanup
     */
    private function cleanup(array $targets, int $batchSize, int $budget = 120, ?LoggerInterface $logger = null)
    {
        $settings = new RetentionSettings(['batchSize' => $batchSize, 'timeBudgetSeconds' => $budget]);

        return new RetentionCleanup($targets, $settings, null, $logger, function () {
            return $this->now;
        });
    }

    /**
     * A target that returns (or throws) the given results batch by batch, each batch taking $seconds on the clock.
     *
     * @param  string  $name
     * @param  int     $days
     * @param  array   $results
     * @param  float   $seconds
     * @return RetentionTarget The anonymous target; its calls are [cutoff, limit].
     */
    private function target(string $name, int $days, array $results, float $seconds = 0.0)
    {
        $clock = function (float $seconds) {
            $this->now += $seconds;
        };

        return new class ($name, $days, $results, $seconds, $clock) implements RetentionTarget {
            public $calls = [];
            private $name;
            private $days;
            private $results;
            private $seconds;
            private $clock;

            public function __construct(string $name, int $days, array $results, float $seconds, callable $clock)
            {
                $this->name = $name;
                $this->days = $days;
                $this->results = $results;
                $this->seconds = $seconds;
                $this->clock = $clock;
            }

            public function name(): string
            {
                return $this->name;
            }

            public function periodDays(): int
            {
                return $this->days;
            }

            public function deleteBatch(\DateTimeImmutable $cutoff, int $limit): int
            {
                $this->calls[] = [$cutoff, $limit];
                ($this->clock)($this->seconds);
                $result = array_shift($this->results) ?? 0;
                if ($result instanceof \Throwable) {
                    throw $result;
                }

                return $result;
            }
        };
    }
}
