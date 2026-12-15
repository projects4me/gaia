<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Gives back the jobs of workers that died or hung (Runtime D-006; Process Platform — Durable runtime 4.5): a leased
 * job whose lease expired counts a failed attempt (outcome lease_expired, retryable) and goes back to queued, or to
 * dead when JobFailurePolicy no longer retries it.
 *
 * A pass reaps in bounded batches, each in its own transaction that first takes a transaction-scoped advisory try-lock
 * on a fixed key: only one reaper works at a time, and a reaper that finds the lock taken stops, since another is
 * reaping. The expired jobs are locked FOR UPDATE SKIP LOCKED, so a job a worker is finishing right now (its succeed
 * or fail holds the row) is left to that worker.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LeaseReaper
{
    /**
     * The outcome of the attempt a reaped job counts.
     */
    public const OUTCOME_LEASE_EXPIRED = 'lease_expired';

    /**
     * The name of the advisory lock only one reaper holds at a time.
     */
    public const LOCK_NAME = PostgresJobQueue::CHANNEL . '.reaper';

    /**
     * How many jobs one batch reaps at most.
     */
    public const BATCH_SIZE = 50;

    /**
     * How many batches one pass reaps at most; what is left waits for the next pass.
     */
    public const MAX_BATCHES = 20;

    /**
     * Now, in UTC, as the timestamp the job columns hold.
     */
    private const NOW = "(now() AT TIME ZONE 'UTC')";

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @var JobFailurePolicy
     */
    private $failurePolicy;

    /**
     * @var int
     */
    private $batchSize;

    /**
     * @param AdapterInterface $db A connection the reaper's transactions run on, outside any other transaction
     * @param RuntimeConfig $config
     * @param JobFailurePolicy|null $failurePolicy The configured policy by default
     * @param int $batchSize How many jobs one batch reaps at most
     */
    public function __construct(
        AdapterInterface $db,
        RuntimeConfig $config,
        ?JobFailurePolicy $failurePolicy = null,
        int $batchSize = self::BATCH_SIZE
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('A reap batch takes at least one job.');
        }
        $this->db = $db;
        $this->config = $config;
        $this->failurePolicy = $failurePolicy ?? new JobFailurePolicy($config);
        $this->batchSize = $batchSize;
    }

    /**
     * Reap the expired leases, batch by batch, until none is left, another reaper holds the lock, or MAX_BATCHES ran.
     *
     * @return array[] The reaped jobs: id, lane, kind and status (queued or dead), in reap order
     * @throws \LogicException When a transaction is open on the connection
     */
    public function reap(): array
    {
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('The reaper commits its own transactions; call it outside one.');
        }

        $reaped = [];
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $jobs = $this->reapBatch();
            if ($jobs === null) {
                break;
            }
            array_push($reaped, ...$jobs);
            if (count($jobs) < $this->batchSize) {
                break;
            }
        }

        return $reaped;
    }

    /**
     * Reap one batch in its own transaction.
     *
     * @return array[]|null The reaped jobs, or null when another reaper holds the lock
     */
    private function reapBatch(): ?array
    {
        $this->db->begin();
        try {
            $jobs = $this->locked() ? $this->expire($this->expired()) : null;
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $jobs;
    }

    /**
     * @return bool Whether this transaction took the reaper's lock
     */
    private function locked(): bool
    {
        $row = $this->db->fetchOne(
            'SELECT 1 AS locked WHERE pg_try_advisory_xact_lock(hashtext(?))',
            Enum::FETCH_ASSOC,
            [self::LOCK_NAME]
        );

        return (bool) $row;
    }

    /**
     * Lock a batch of leased jobs whose lease expired, oldest lease first. The attempt that expired is taken to have
     * started when its lease was last taken or renewed.
     *
     * @return array[]
     */
    private function expired(): array
    {
        return $this->db->fetchAll(
            'SELECT id, lane, kind, attempts, "maxAttempts", payload, "leaseOwner", "leaseExpiresAt", ' . self::NOW . ' AS now,'
            . ' "leaseExpiresAt" - make_interval(secs => CAST(? AS int)) AS "startedAt",'
            . ' CASE WHEN attempts <= 1 THEN "leaseExpiresAt" - make_interval(secs => CAST(? AS int))'
            . ' ELSE LEAST("leaseExpiresAt" - make_interval(secs => CAST(? AS int)), (SELECT MAX(a."startedAt")'
            . ' FROM job_attempts a WHERE a."jobId" = jobs.id AND a.attempt = 1)) END AS "firstAttemptAt"'
            . ' FROM jobs WHERE status = \'leased\' AND "leaseExpiresAt" < ' . self::NOW
            . ' ORDER BY "leaseExpiresAt" FOR UPDATE SKIP LOCKED LIMIT CAST(? AS int)',
            Enum::FETCH_ASSOC,
            [$this->config->leaseSeconds(), $this->config->leaseSeconds(), $this->config->leaseSeconds(), $this->batchSize]
        );
    }

    /**
     * Move each locked job on as the failure policy decides, record its attempt, and wake the lanes of jobs due again
     * at once.
     *
     * @param array[] $jobs
     * @return array[] id, lane, kind and status of each
     */
    private function expire(array $jobs): array
    {
        $reaped = [];
        $wake = [];
        foreach ($jobs as $job) {
            $failure = $this->expireOne($job);
            $reaped[] = ['id' => $job['id'], 'lane' => $job['lane'], 'kind' => $job['kind'], 'status' => $failure->status()];
            if (!$failure->isDead() && $failure->dueAt() <= new \DateTimeImmutable($job['now'], $this->utc())) {
                $wake[$job['lane']] = true;
            }
        }
        foreach (array_keys($wake) as $lane) {
            $this->db->fetchOne('SELECT pg_notify(?, ?)', Enum::FETCH_ASSOC, [PostgresJobQueue::CHANNEL, $lane]);
        }

        return $reaped;
    }

    /**
     * @param array $job A locked row of expired()
     * @return JobFailure
     */
    private function expireOne(array $job): JobFailure
    {
        $utc = $this->utc();
        $failure = $this->failurePolicy->decide(
            $job['kind'],
            (int) $job['attempts'],
            (int) $job['maxAttempts'],
            new \DateTimeImmutable($job['firstAttemptAt'], $utc),
            new \DateTimeImmutable($job['now'], $utc),
            new RetryableJobError(
                "The lease of worker '{$job['leaseOwner']}' expired at {$job['leaseExpiresAt']} UTC before the job"
                . ' finished: the worker died or hung.'
            ),
            NewJob::retryOf((string) $job['payload'])
        );
        $dueAt = $failure->dueAt() === null ? null : $failure->dueAt()->setTimezone($utc)->format('Y-m-d H:i:s.u');

        $this->db->execute(
            'UPDATE jobs SET status = ?, "dueAt" = COALESCE(CAST(? AS timestamp), "dueAt"), "lastError" = ?,'
            . ' "leaseExpiresAt" = NULL,'
            . ' "leaseOwner" = CASE WHEN CAST(? AS boolean) THEN "leaseOwner" ELSE NULL END,'
            . ' "finishedAt" = CASE WHEN CAST(? AS boolean) THEN ' . self::NOW . ' ELSE NULL END'
            . ' WHERE id = ?',
            [
                $failure->status(),
                $dueAt,
                $failure->error(),
                $failure->isDead() ? 'true' : 'false',
                $failure->isDead() ? 'true' : 'false',
                $job['id'],
            ]
        );
        $this->db->execute(
            'INSERT INTO job_attempts (id, "jobId", attempt, outcome, "errorClass", error, "durationMs", "startedAt")'
            . ' VALUES (?, ?, CAST(? AS int), ?, ?, ?, NULL, CAST(? AS timestamp))',
            [
                create_guid(),
                $job['id'],
                (int) $job['attempts'],
                self::OUTCOME_LEASE_EXPIRED,
                $failure->errorClass(),
                $failure->error(),
                $job['startedAt'],
            ]
        );

        return $failure;
    }

    /**
     * @return \DateTimeZone
     */
    private function utc(): \DateTimeZone
    {
        return new \DateTimeZone('UTC');
    }
}
