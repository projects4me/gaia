<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobTimeBudgetExceeded;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Runtime\WorkerStopping;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WorkerSignals: stop requests, the time budget and, when pcntl is loaded, the alarms that interrupt a
 * handler.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerSignalsTest extends TestCase
{
    /**
     * @var float
     */
    private $now = 1000.0;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if (WorkerSignals::supported()) {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
        }
    }

    /**
     * A job that returns within its budget passes; one that ran past it fails as retryable.
     *
     * @return void
     */
    public function testFinishJobFailsAJobPastItsBudget()
    {
        $signals = $this->signals();
        $signals->startJob('test.kind', 5);
        $this->now += 5;
        $signals->finishJob();

        $signals->startJob('test.kind', 5);
        $this->now += 5.5;
        try {
            $signals->finishJob();
            $this->fail('A job past its budget passed.');
        } catch (JobTimeBudgetExceeded $e) {
            $this->assertInstanceOf(RetryableJobError::class, $e);
            $this->assertStringContainsString("5 s time budget of the kind 'test.kind'", $e->getMessage());
        }

        // The clock stopped: a later finish does not fail again.
        $this->now += 100;
        $signals->finishJob();
    }

    /**
     * A stop request is remembered once; the grace period is at least a second.
     *
     * @return void
     */
    public function testRequestStop()
    {
        $signals = $this->signals();
        $this->assertFalse($signals->stopRequested());
        $signals->requestStop();
        $signals->requestStop();
        $this->assertTrue($signals->stopRequested());
        $this->assertSame(1, (new WorkerSignals(0))->graceSeconds());
    }

    /**
     * With pcntl, SIGTERM asks to stop and the alarm interrupts a handler past its budget.
     *
     * @return void
     */
    public function testSigtermAndTheBudgetAlarmWithPcntl()
    {
        if (!WorkerSignals::supported()) {
            $this->markTestSkipped('The pcntl extension is not loaded.');
        }
        $signals = new WorkerSignals(25);
        $this->assertTrue($signals->install());
        $this->assertTrue($signals->interrupts());

        posix_kill(getmypid(), SIGTERM);
        $this->assertTrue($signals->stopRequested());

        $signals = new WorkerSignals(25);
        $signals->install();
        $signals->startJob('test.slow', 1);
        $started = microtime(true);
        try {
            $this->busyFor(4);
            $this->fail('The budget alarm did not interrupt the handler.');
        } catch (JobTimeBudgetExceeded $e) {
            $this->assertLessThan(3, microtime(true) - $started);
        }
    }

    /**
     * With pcntl, a stop during a job interrupts it when the grace period runs out.
     *
     * @return void
     */
    public function testTheGraceAlarmInterruptsAJobWithPcntl()
    {
        if (!WorkerSignals::supported()) {
            $this->markTestSkipped('The pcntl extension is not loaded.');
        }
        $signals = new WorkerSignals(1);
        $signals->install();
        $signals->startJob('test.slow', 60);
        posix_kill(getmypid(), SIGTERM);
        $started = microtime(true);
        try {
            $this->busyFor(4);
            $this->fail('The grace alarm did not interrupt the handler.');
        } catch (WorkerStopping $e) {
            $this->assertLessThan(3, microtime(true) - $started);
        }
    }

    /**
     * With pcntl, a handler that swallows the budget interrupt still fails: finishJob throws it again.
     *
     * @return void
     */
    public function testASwallowedInterruptIsThrownAgainWithPcntl()
    {
        if (!WorkerSignals::supported()) {
            $this->markTestSkipped('The pcntl extension is not loaded.');
        }
        $signals = new WorkerSignals(25);
        $signals->install();
        $signals->startJob('test.slow', 1);
        try {
            $this->busyFor(3);
        } catch (JobTimeBudgetExceeded $swallowed) {
            // A handler catching every Throwable.
        }

        $this->expectException(JobTimeBudgetExceeded::class);
        $signals->finishJob();
    }

    /**
     * @return WorkerSignals A WorkerSignals on the test's clock, without signal handlers
     */
    private function signals(): WorkerSignals
    {
        return new WorkerSignals(25, function (): float {
            return $this->now;
        });
    }

    /**
     * Sleep in short steps for up to $seconds, as a handler doing work would.
     *
     * @param int $seconds
     * @return void
     */
    private function busyFor(int $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            usleep(50000);
        }
    }
}
