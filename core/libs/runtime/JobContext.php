<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * What a running handler may ask of its worker: to keep the job's lease, and to do something once the job's transaction
 * has committed. The lease is renewed on the worker's control connection, outside the handler's transaction, so the
 * renewal is visible at once.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobContext
{
    /**
     * @var JobQueue
     */
    private $queue;

    /**
     * @var string
     */
    private $jobId;

    /**
     * @var string
     */
    private $worker;

    /**
     * @var callable[]
     */
    private $afterCommit = [];

    /**
     * @param JobQueue $queue The queue on the worker's control connection
     * @param string $jobId
     * @param string $worker The lease owner
     */
    public function __construct(JobQueue $queue, string $jobId, string $worker)
    {
        $this->queue = $queue;
        $this->jobId = $jobId;
        $this->worker = $worker;
    }

    /**
     * Extend the job's lease by one lease period. A handler that runs longer than the lease calls this before the
     * lease runs out. It does not extend the kind's time budget.
     *
     * @return bool False when the worker no longer holds the job (cancelled, or the lease was taken back): the
     *              handler should stop, as its work will not be committed
     */
    public function renewLease(): bool
    {
        return $this->queue->renewLease($this->jobId, $this->worker);
    }

    /**
     * Whether the job was cancelled, or flagged because its run was. A handler checks this at its safe points (between
     * steps) and stops there; the job then ends as any finished job does, so a step already taken stays taken.
     *
     * @return bool
     */
    public function cancelled(): bool
    {
        return $this->queue->cancelRequested($this->jobId);
    }

    /**
     * Do something once the job's writes and its success have committed, such as telling the outside about them
     * (Runtime D-007). Nothing is done when the job fails, is given back or is lost. The worker calls each callback once,
     * in the order given, after the commit; a callback that throws is logged and does not touch the job, so it must fail
     * open.
     *
     * @param callable $callback fn(): void
     * @return void
     */
    public function afterCommit(callable $callback): void
    {
        $this->afterCommit[] = $callback;
    }

    /**
     * The callbacks given to afterCommit, for the worker.
     *
     * @return callable[]
     */
    public function committedCallbacks(): array
    {
        return $this->afterCommit;
    }
}
