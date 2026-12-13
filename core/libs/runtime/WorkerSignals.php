<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * The worker's signals and deadlines (Runtime D-004): SIGTERM or SIGINT asks the worker to stop, and a running job is
 * held to two deadlines, its kind's time budget and, once a stop was asked, the shutdown grace period.
 *
 * With the pcntl extension, signals are handled asynchronously and SIGALRM interrupts the handler at the nearer
 * deadline: JobTimeBudgetExceeded past the budget, WorkerStopping past the grace period. Without it (or when told not
 * to install), nothing interrupts a handler: the budget is checked when it returns (finishJob), and a stop is only
 * seen when requestStop is called.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerSignals
{
    /**
     * @var int
     */
    private $graceSeconds;

    /**
     * @var callable fn(): float, now in seconds
     */
    private $now;

    /**
     * Whether SIGALRM interrupts handlers (pcntl handlers installed).
     *
     * @var bool
     */
    private $interrupts = false;

    /**
     * @var bool
     */
    private $stopRequested = false;

    /**
     * When the grace period ends, once a stop was asked.
     *
     * @var float|null
     */
    private $graceDeadline;

    /**
     * The running job's kind, budget and the time its budget runs out.
     *
     * @var string|null
     */
    private $kind;

    /**
     * @var int
     */
    private $budgetSeconds = 0;

    /**
     * @var float|null
     */
    private $budgetDeadline;

    /**
     * The interrupt thrown into the running job, kept so a handler that swallows it cannot finish the job anyway.
     *
     * @var WorkerStopping|JobTimeBudgetExceeded|null
     */
    private $fired;

    /**
     * @param int $graceSeconds How long a running job may go on after a stop was asked
     * @param callable|null $now fn(): float, now in seconds; microtime(true) by default
     */
    public function __construct(int $graceSeconds, ?callable $now = null)
    {
        $this->graceSeconds = max(1, $graceSeconds);
        $this->now = $now ?? function (): float {
            return microtime(true);
        };
    }

    /**
     * Whether this PHP can handle signals (the pcntl extension is loaded).
     *
     * @return bool
     */
    public static function supported(): bool
    {
        return function_exists('pcntl_signal') && function_exists('pcntl_async_signals') && function_exists('pcntl_alarm');
    }

    /**
     * Handle SIGTERM and SIGINT as a stop request and SIGALRM as a deadline, when pcntl is loaded.
     *
     * @return bool Whether the handlers were installed
     */
    public function install(): bool
    {
        if (!self::supported()) {
            return false;
        }
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->requestStop();
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGALRM, function (): void {
            $this->onAlarm();
        });
        $this->interrupts = true;

        return true;
    }

    /**
     * @return bool Whether a deadline interrupts the running handler, rather than being checked when it returns
     */
    public function interrupts(): bool
    {
        return $this->interrupts;
    }

    /**
     * Ask the worker to stop: it claims nothing more, and a running job has the grace period to finish. Asking again
     * changes nothing.
     *
     * @return void
     */
    public function requestStop(): void
    {
        if ($this->stopRequested) {
            return;
        }
        $this->stopRequested = true;
        $this->graceDeadline = ($this->now)() + $this->graceSeconds;
        $this->arm();
    }

    /**
     * @return bool
     */
    public function stopRequested(): bool
    {
        return $this->stopRequested;
    }

    /**
     * @return int
     */
    public function graceSeconds(): int
    {
        return $this->graceSeconds;
    }

    /**
     * Start the clock of a job about to run.
     *
     * @param string $kind
     * @param int $budgetSeconds
     * @return void
     */
    public function startJob(string $kind, int $budgetSeconds): void
    {
        $this->kind = $kind;
        $this->fired = null;
        $this->budgetSeconds = max(1, $budgetSeconds);
        $this->budgetDeadline = ($this->now)() + $this->budgetSeconds;
        $this->arm();
    }

    /**
     * The handler returned: stop the clock, and fail the job when it ran past its budget or swallowed an interrupt.
     *
     * @return void
     * @throws WorkerStopping|JobTimeBudgetExceeded
     */
    public function finishJob(): void
    {
        $fired = $this->fired;
        $this->fired = null;
        if ($fired !== null) {
            $this->abandonJob();
            throw $fired;
        }
        $kind = $this->kind;
        $budget = $this->budgetSeconds;
        $over = $this->budgetDeadline !== null && ($this->now)() > $this->budgetDeadline;
        $this->abandonJob();
        if ($over) {
            throw new JobTimeBudgetExceeded((string) $kind, $budget);
        }
    }

    /**
     * Stop the clock without checking it (the handler threw).
     *
     * @return void
     */
    public function abandonJob(): void
    {
        $this->kind = null;
        $this->budgetDeadline = null;
        if ($this->interrupts) {
            pcntl_alarm(0);
        }
    }

    /**
     * SIGALRM: throw into the handler when a deadline has passed, or wait for the nearer one.
     *
     * @return void
     * @throws WorkerStopping|JobTimeBudgetExceeded
     */
    private function onAlarm(): void
    {
        if ($this->budgetDeadline === null) {
            return;
        }
        $now = ($this->now)();
        if ($this->graceDeadline !== null && $now >= $this->graceDeadline) {
            $this->abandonJob();
            throw $this->fired = new WorkerStopping($this->graceSeconds);
        }
        if ($now >= $this->budgetDeadline) {
            $kind = (string) $this->kind;
            $budget = $this->budgetSeconds;
            $this->abandonJob();
            throw $this->fired = new JobTimeBudgetExceeded($kind, $budget);
        }
        $this->arm();
    }

    /**
     * Set the alarm for the nearer deadline of the running job.
     *
     * @return void
     */
    private function arm(): void
    {
        if (!$this->interrupts || $this->budgetDeadline === null) {
            return;
        }
        $deadline = $this->graceDeadline === null ? $this->budgetDeadline : min($this->budgetDeadline, $this->graceDeadline);
        pcntl_alarm(max(1, (int) ceil($deadline - ($this->now)())));
    }
}
