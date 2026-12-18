<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * The durable runtime's job queue (PP-002; Runtime D-001): the boundary that keeps the queue's backend replaceable.
 * A job is queued, claimed by a worker under a lease, and ends succeeded, cancelled or, after failed attempts that
 * JobFailurePolicy no longer retries, dead; LeaseReaper gives back a job whose lease expired.
 *
 * A job is returned as its row: column name => value, as stored (payload as JSON, times in UTC).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface JobQueue
{
    /**
     * Queue a job inside the caller's transaction, so it exists if and only if the caller's write commits (PP-001).
     * When a live (queued or leased) job already has the same idempotency key, nothing is queued and that job is
     * returned. A job due now wakes the lane's workers when the transaction commits.
     *
     * @param NewJob $job
     * @return array The queued job, or the live job with the same idempotency key
     * @throws \LogicException When no transaction is open
     * @throws \InvalidArgumentException When the job's lane is not open
     * @throws QueueCeilingReached When the job is a bulk job and the queue is at the ceiling
     */
    public function enqueue(NewJob $job): array;

    /**
     * Lease up to $batch due jobs of a lane to a worker, lowest priority then earliest dueAt first, counting an
     * attempt for each. A job is skipped while its concurrency key has as many leased jobs as its cap. Two workers
     * claiming at once never get the same job. Runs in its own transaction.
     *
     * @param string $lane
     * @param string $worker The worker's name, recorded as the lease owner
     * @param int|null $batch At most this many jobs; null for the configured batch size
     * @param float $capFactor The share of each key's cap in force for this claim (backpressure halves it): above 0 and
     *                         at most 1; a key's effective cap is at least 1
     * @return array[] The leased jobs, in claim order
     * @throws \LogicException When a transaction is open
     * @throws \InvalidArgumentException When the lane is not open, the worker has no name or the batch is not positive
     */
    public function claim(string $lane, string $worker, ?int $batch = null, float $capFactor = 1.0): array;

    /**
     * Extend the lease of a job the worker still holds by one lease period (the handler's heartbeat).
     *
     * @param string $jobId
     * @param string $worker
     * @return bool False when the worker no longer holds the job (cancelled, or the lease was taken back)
     */
    public function renewLease(string $jobId, string $worker): bool;

    /**
     * Mark a job the worker holds as succeeded and record the attempt, inside the caller's transaction, so the
     * handler's own writes and the job's completion commit together.
     *
     * @param string $jobId
     * @param string $worker
     * @param \DateTimeInterface $startedAt When the handler started, for the attempt's duration
     * @return bool False when the worker no longer holds the job
     * @throws \LogicException When no transaction is open
     */
    public function succeed(string $jobId, string $worker, \DateTimeInterface $startedAt): bool;

    /**
     * Record a failed attempt of a job the worker holds and move the job on as JobFailurePolicy decides: queued again
     * at its retry time (the lane's workers woken when that is now) or dead with finishedAt set. The job keeps the
     * error as lastError and the attempt row keeps its outcome, error class, error and duration. A rate-limited
     * attempt is given back, so it does not count towards maxAttempts. Runs in its own transaction, after the
     * handler's transaction was rolled back.
     *
     * @param string $jobId
     * @param string $worker
     * @param \DateTimeInterface $startedAt When the handler started, for the attempt's duration
     * @param \Throwable $error What the handler threw
     * @return JobFailure|null What happened to the job; null when the worker no longer holds it
     * @throws \LogicException When a transaction is open
     */
    public function fail(string $jobId, string $worker, \DateTimeInterface $startedAt, \Throwable $error): ?JobFailure;

    /**
     * Give a job the worker holds back to the queue without counting the attempt (a worker shutting down), and wake
     * the lane's workers.
     *
     * @param string $jobId
     * @param string $worker
     * @return bool False when the worker no longer holds the job
     */
    public function release(string $jobId, string $worker): bool;

    /**
     * Cancel a queued or leased job. A worker holding it finds out at its next renewLease or succeed.
     *
     * @param string $jobId
     * @return bool False when the job is not queued or leased
     */
    public function cancel(string $jobId): bool;

    /**
     * Cancel the live (queued or leased) job with this idempotency key, if there is one. A worker holding it finds out
     * at its next renewLease or succeed.
     *
     * @param string $idempotencyKey
     * @return bool False when no live job has the key
     */
    public function cancelLive(string $idempotencyKey): bool;

    /**
     * Queue a dead job again (an operator's replay): due now, its attempts reset, its lease and finish cleared, with
     * the same idempotency key, and wake the lane's workers. Its attempt history and last error stay.
     *
     * @param string $jobId
     * @return bool False when the job is not dead, or a live job already has its idempotency key
     */
    public function replay(string $jobId): bool;

    /**
     * Cancel the queued jobs of a run and flag its leased ones, inside the caller's transaction, so the jobs change
     * with the run. A worker holding a flagged job finishes it; its handler sees the flag through
     * JobContext::cancelled() at its next safe point.
     *
     * @param string $runId
     * @return void
     * @throws \LogicException When no transaction is open
     */
    public function cancelRunJobs(string $runId): void;

    /**
     * Whether the job was cancelled, or flagged when its run was.
     *
     * @param string $jobId
     * @return bool
     */
    public function cancelRequested(string $jobId): bool;

    /**
     * Set the cap of one exact concurrency key (Runtime D-013): how many jobs carrying it, as concurrencyKey or
     * groupKey, may be leased at once. It overrides the cap of the key's prefix; null removes it, so the prefix cap
     * (else the default cap) applies again, and removes the key's adaptive cap with it. Wakes the open lanes, since a raised cap leaves room for queued jobs.
     *
     * @param string $key
     * @param int|null $cap From 1 to 2147483647, or null
     * @return void
     * @throws \InvalidArgumentException When the key is empty or too long, or the cap is out of range
     */
    public function setKeyCap(string $key, ?int $cap): void;

    /**
     * Halve a concurrency key's adaptive cap (Integrations D-012), at least 1, starting from its cap (its own, else the
     * configured one) when it has none yet, and restart its count of healthy calls. One statement, so concurrent
     * calls each halve it once.
     *
     * @param string $key
     * @return int The adaptive cap now
     * @throws \InvalidArgumentException When the key is empty or too long
     */
    public function halveAdaptiveCap(string $key): int;

    /**
     * Count one healthy call of a concurrency key with an adaptive cap: every $callsPerStep of them raise the adaptive
     * cap by 1; once it reaches the key's cap it is removed, so the cap alone applies. A key without an adaptive cap
     * is left alone. One statement, so concurrent calls are all counted. Wakes the open lanes when the cap rises.
     *
     * @param string $key
     * @param int $callsPerStep At least 1
     * @return int|null The adaptive cap now; null when the key has none
     * @throws \InvalidArgumentException When the key is empty or too long, or $callsPerStep is below 1
     */
    public function countHealthyCall(string $key, int $callsPerStep): ?int;

    /**
     * Hold a concurrency key until a time (Runtime D-013): no job carrying it is claimed before then, and its jobs stay
     * queued. A far future time holds it until releaseKey; a time already past releases it. Holding a held key again
     * replaces its time and reason. A hold that runs out needs no call: every clock tick makes the workers claim
     * every lane.
     *
     * @param string $key
     * @param \DateTimeInterface $until
     * @param string $reason Why, e.g. circuit_open
     * @return void
     * @throws \InvalidArgumentException When the key or the reason is empty or too long
     */
    public function holdKey(string $key, \DateTimeInterface $until, string $reason): void;

    /**
     * Release a held concurrency key, so its jobs are claimed again, and wake the open lanes. Releasing a key that is
     * not held changes nothing.
     *
     * @param string $key
     * @return void
     * @throws \InvalidArgumentException When the key is empty or too long
     */
    public function releaseKey(string $key): void;
}
