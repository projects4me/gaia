<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The job queue on Postgres (PP-002; Runtime D-001, D-002): the `jobs` and `job_attempts` tables, claimed with
 * FOR UPDATE SKIP LOCKED and woken with NOTIFY p4m_jobs. Every value is a bound parameter; times are UTC.
 *
 * Claiming takes one short transaction: the candidate query (the section 4.1 select, already skipping keys at their
 * cap as far as it can see) locks the due jobs no other claimer holds; a transaction-scoped advisory try-lock per
 * concurrency key then keeps two claimers from leasing jobs of one key at once, a fresh count of the key's leased
 * jobs (a new snapshot, taken after the lock) decides how many more it may lease, and one UPDATE leases the chosen
 * jobs. A key another claimer is busy with is skipped, like a locked row.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PostgresJobQueue implements JobQueue
{
    /**
     * The channel workers LISTEN on; the payload is the lane.
     */
    public const CHANNEL = 'p4m_jobs';

    /**
     * Now, in UTC, as the timestamp the job columns hold.
     */
    private const NOW = "(now() AT TIME ZONE 'UTC')";

    /**
     * How many candidate reads one claim makes at most to fill its batch past jobs of keys at their cap.
     */
    private const CLAIM_ROUNDS = 4;

    /**
     * Postgres' SQLSTATE for a unique index violation.
     */
    private const UNIQUE_VIOLATION = '23505';

    /**
     * When the held job's retry window started (bind the attempt's start twice): its latest attempt 1, so a replay
     * (which counts attempts from 0 again) gets a fresh window rather than the one its first life used up.
     */
    private const FIRST_ATTEMPT_AT = 'CASE WHEN attempts <= 1 THEN CAST(? AS timestamp)'
        . ' ELSE LEAST(CAST(? AS timestamp), (SELECT MAX(a."startedAt") FROM job_attempts a'
        . ' WHERE a."jobId" = jobs.id AND a.attempt = 1)) END';

    /**
     * The due, unlocked jobs of a lane in claim order, skipping concurrency keys already at their cap. Served by the
     * partial index jobs_claim. Parameters: lane, caps by key prefix (JSON), default cap, ids to skip (JSON), batch.
     */
    public const CLAIM_CANDIDATES = 'SELECT j.id, j."concurrencyKey" FROM jobs j'
        . ' WHERE j.lane = ? AND j.status = \'queued\' AND j."dueAt" <= ' . self::NOW
        . ' AND (j."concurrencyKey" IS NULL OR ('
        . 'SELECT COUNT(*) FROM jobs l WHERE l.status = \'leased\' AND l."concurrencyKey" = j."concurrencyKey"'
        . ') < COALESCE(('
        . 'SELECT CAST(c.value AS int) FROM jsonb_each_text(CAST(? AS jsonb)) AS c'
        . ' WHERE starts_with(j."concurrencyKey", c.key) ORDER BY length(c.key) DESC LIMIT 1'
        . '), CAST(? AS int)))'
        . ' AND j.id NOT IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))'
        . ' ORDER BY j.priority, j."dueAt"'
        . ' FOR UPDATE OF j SKIP LOCKED'
        . ' LIMIT CAST(? AS int)';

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
     * @param AdapterInterface $db The connection the caller's transaction runs on
     * @param RuntimeConfig $config
     * @param JobFailurePolicy|null $failurePolicy What happens to a job after a failed attempt; the configured policy
     *                                            by default
     */
    public function __construct(AdapterInterface $db, RuntimeConfig $config, ?JobFailurePolicy $failurePolicy = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->failurePolicy = $failurePolicy ?? new JobFailurePolicy($config);
    }

    /**
     * {@inheritdoc}
     */
    public function enqueue(NewJob $job): array
    {
        if (!$this->db->isUnderTransaction()) {
            throw new \LogicException('A job can only be queued inside the transaction of the write it belongs to.');
        }
        $this->requireOpenLane($job->lane());

        // A live job with the same key may finish between the refused insert and the read; insert again then.
        for ($try = 0; $try < 3; $try++) {
            $row = $this->insert($job);
            if ($row !== null) {
                if ($row['dueNow']) {
                    $this->notify($job->lane());
                }
                unset($row['dueNow']);

                return $row;
            }
            $live = $this->db->fetchOne(
                'SELECT * FROM jobs WHERE "idempotencyKey" = ? AND status IN (\'queued\', \'leased\')',
                Enum::FETCH_ASSOC,
                [$job->idempotencyKey()]
            );
            if ($live) {
                return $live;
            }
            if ($job->idempotencyKey() === null) {
                break;
            }
        }

        throw new \RuntimeException('The job could not be queued: its idempotency key kept changing hands.');
    }

    /**
     * {@inheritdoc}
     */
    public function claim(string $lane, string $worker, ?int $batch = null): array
    {
        $this->requireOpenLane($lane);
        if ($worker === '') {
            throw new \InvalidArgumentException('A claim needs the worker\'s name.');
        }
        $batch = $batch ?? $this->config->batchSize();
        if ($batch < 1) {
            throw new \InvalidArgumentException('A claim takes at least one job.');
        }
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('A claim commits its own transaction; call it outside one.');
        }

        $this->db->begin();
        try {
            $jobs = $this->fill($lane, $worker, $batch);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $jobs;
    }

    /**
     * {@inheritdoc}
     */
    public function renewLease(string $jobId, string $worker): bool
    {
        $this->db->execute(
            'UPDATE jobs SET "leaseExpiresAt" = ' . self::NOW . ' + make_interval(secs => CAST(? AS int))'
            . ' WHERE id = ? AND status = \'leased\' AND "leaseOwner" = ?',
            [$this->config->leaseSeconds(), $jobId, $worker]
        );

        return $this->db->affectedRows() > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function succeed(string $jobId, string $worker, \DateTimeInterface $startedAt): bool
    {
        if (!$this->db->isUnderTransaction()) {
            throw new \LogicException('A job can only succeed inside the transaction of its handler\'s writes.');
        }
        $job = $this->db->fetchOne(
            'UPDATE jobs SET status = \'succeeded\', "finishedAt" = ' . self::NOW . ', "leaseExpiresAt" = NULL'
            . ' WHERE id = ? AND status = \'leased\' AND "leaseOwner" = ? RETURNING attempts',
            Enum::FETCH_ASSOC,
            [$jobId, $worker]
        );
        if (!$job) {
            return false;
        }
        $this->db->execute(
            'INSERT INTO job_attempts (id, "jobId", attempt, outcome, "durationMs", "startedAt")'
            . ' VALUES (?, ?, CAST(? AS int), \'succeeded\', GREATEST(0, CAST(EXTRACT(EPOCH FROM ('
            . self::NOW . ' - CAST(? AS timestamp))) * 1000 AS int)), CAST(? AS timestamp))',
            [
                create_guid(),
                $jobId,
                (int) $job['attempts'],
                gmdate('Y-m-d H:i:s', $startedAt->getTimestamp()),
                gmdate('Y-m-d H:i:s', $startedAt->getTimestamp()),
            ]
        );

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function fail(string $jobId, string $worker, \DateTimeInterface $startedAt, \Throwable $error): ?JobFailure
    {
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('A failed attempt is recorded in its own transaction; call fail outside one.');
        }
        $started = gmdate('Y-m-d H:i:s', $startedAt->getTimestamp());

        $this->db->begin();
        try {
            $failure = $this->recordFailure($jobId, $worker, $started, $error);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $failure;
    }

    /**
     * {@inheritdoc}
     */
    public function release(string $jobId, string $worker): bool
    {
        $released = $this->db->fetchAll(
            'WITH released AS ('
            . 'UPDATE jobs SET status = \'queued\', "leaseOwner" = NULL, "leaseExpiresAt" = NULL,'
            . ' attempts = GREATEST(attempts - 1, 0)'
            . ' WHERE id = ? AND status = \'leased\' AND "leaseOwner" = ? RETURNING lane'
            . ') SELECT pg_notify(?, lane) FROM released',
            Enum::FETCH_ASSOC,
            [$jobId, $worker, self::CHANNEL]
        );

        return count($released) > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function cancel(string $jobId): bool
    {
        $this->db->execute(
            'UPDATE jobs SET status = \'cancelled\', "finishedAt" = ' . self::NOW . ', "leaseExpiresAt" = NULL'
            . ' WHERE id = ? AND status IN (\'queued\', \'leased\')',
            [$jobId]
        );

        return $this->db->affectedRows() > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function cancelLive(string $idempotencyKey): bool
    {
        $this->db->execute(
            'UPDATE jobs SET status = \'cancelled\', "finishedAt" = ' . self::NOW . ', "leaseExpiresAt" = NULL'
            . ' WHERE "idempotencyKey" = ? AND status IN (\'queued\', \'leased\')',
            [$idempotencyKey]
        );

        return $this->db->affectedRows() > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function replay(string $jobId): bool
    {
        try {
            $replayed = $this->db->fetchAll(
                'WITH replayed AS ('
                . 'UPDATE jobs SET status = \'queued\', attempts = 0, "dueAt" = ' . self::NOW . ','
                . ' "leaseOwner" = NULL, "leaseExpiresAt" = NULL, "finishedAt" = NULL, "cancelRequestedAt" = NULL'
                . ' WHERE id = ? AND status = \'dead\' AND NOT EXISTS ('
                . 'SELECT 1 FROM jobs live WHERE live."idempotencyKey" = jobs."idempotencyKey"'
                . ' AND live.status IN (\'queued\', \'leased\'))'
                . ' RETURNING lane'
                . ') SELECT pg_notify(?, lane) FROM replayed',
                Enum::FETCH_ASSOC,
                [$jobId, self::CHANNEL]
            );
        } catch (\PDOException $e) {
            // Two replays of dead jobs with one key raced past the NOT EXISTS: the live index lets one through.
            if ($e->getCode() === self::UNIQUE_VIOLATION) {
                return false;
            }
            throw $e;
        }

        return count($replayed) > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function cancelRunJobs(string $runId): void
    {
        if (!$this->db->isUnderTransaction()) {
            throw new \LogicException('A run\'s jobs are cancelled only inside the transaction that cancels the run.');
        }
        $this->db->execute(
            'UPDATE jobs SET status = \'cancelled\', "finishedAt" = ' . self::NOW
            . ' WHERE "runId" = ? AND status = \'queued\'',
            [$runId]
        );
        $this->db->execute(
            'UPDATE jobs SET "cancelRequestedAt" = ' . self::NOW
            . ' WHERE "runId" = ? AND status = \'leased\' AND "cancelRequestedAt" IS NULL',
            [$runId]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function cancelRequested(string $jobId): bool
    {
        return (bool) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM jobs WHERE id = ? AND (status = \'cancelled\' OR "cancelRequestedAt" IS NOT NULL)',
            [$jobId]
        );
    }

    /**
     * Lock the held job, let the policy decide, then move the job and write the attempt.
     *
     * @param string $jobId
     * @param string $worker
     * @param string $started When the handler started, in UTC
     * @param \Throwable $error
     * @return JobFailure|null Null when the worker no longer holds the job
     */
    private function recordFailure(string $jobId, string $worker, string $started, \Throwable $error): ?JobFailure
    {
        $job = $this->db->fetchOne(
            'SELECT lane, kind, attempts, "maxAttempts", payload, ' . self::NOW . ' AS now,'
            . ' ' . self::FIRST_ATTEMPT_AT . ' AS "firstAttemptAt"'
            . ' FROM jobs WHERE id = ? AND status = \'leased\' AND "leaseOwner" = ? FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$started, $started, $jobId, $worker]
        );
        if (!$job) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable($job['now'], $utc);
        $failure = $this->failurePolicy->decide(
            $job['kind'],
            (int) $job['attempts'],
            (int) $job['maxAttempts'],
            new \DateTimeImmutable($job['firstAttemptAt'], $utc),
            $now,
            $error,
            NewJob::retryOf((string) $job['payload'])
        );
        $dueAt = $failure->dueAt() === null ? null : $failure->dueAt()->setTimezone($utc)->format('Y-m-d H:i:s.u');

        $this->db->execute(
            'UPDATE jobs SET status = ?, "dueAt" = COALESCE(CAST(? AS timestamp), "dueAt"), "lastError" = ?,'
            . ' attempts = attempts - CAST(? AS int), "leaseExpiresAt" = NULL, "expectBy" = NULL,'
            . ' "leaseOwner" = CASE WHEN CAST(? AS boolean) THEN "leaseOwner" ELSE NULL END,'
            . ' "finishedAt" = CASE WHEN CAST(? AS boolean) THEN ' . self::NOW . ' ELSE NULL END'
            . ' WHERE id = ?',
            [
                $failure->status(),
                $dueAt,
                $failure->error(),
                $failure->counted() ? 0 : 1,
                $failure->isDead() ? 'true' : 'false',
                $failure->isDead() ? 'true' : 'false',
                $jobId,
            ]
        );
        $this->db->execute(
            'INSERT INTO job_attempts (id, "jobId", attempt, outcome, "errorClass", error, "durationMs", "startedAt")'
            . ' VALUES (?, ?, CAST(? AS int), ?, ?, ?, GREATEST(0, CAST(EXTRACT(EPOCH FROM ('
            . self::NOW . ' - CAST(? AS timestamp))) * 1000 AS int)), CAST(? AS timestamp))',
            [
                create_guid(),
                $jobId,
                (int) $job['attempts'],
                $failure->outcome(),
                $failure->errorClass(),
                $failure->error(),
                $started,
                $started,
            ]
        );
        if (!$failure->isDead() && $failure->dueAt() <= $now) {
            $this->notify($job['lane']);
        }

        return $failure;
    }

    /**
     * Insert the job unless a live job has its idempotency key. An expected timer gets its expectBy, dueAt plus the
     * timer grace (Clock D-003).
     *
     * @param NewJob $job
     * @return array|null The inserted row plus `dueNow`, or null when the key is taken
     */
    private function insert(NewJob $job): ?array
    {
        $row = $this->db->fetchOne(
            'WITH due AS (SELECT COALESCE(CAST(? AS timestamp), ' . self::NOW . ') AS at)'
            . ' INSERT INTO jobs (id, lane, kind, priority, status, "dueAt", "expectBy", attempts, "maxAttempts",'
            . ' "idempotencyKey", "concurrencyKey", "runId", "stepId", payload, traceparent, "createdAt")'
            . ' SELECT ?, ?, ?, CAST(? AS int), \'queued\', due.at,'
            . ' due.at + make_interval(secs => CAST(? AS int)), 0,'
            . ' CAST(? AS int), ?, ?, ?, ?, ?, ?, ' . self::NOW . ' FROM due'
            . ' ON CONFLICT ("idempotencyKey") WHERE status IN (\'queued\', \'leased\') DO NOTHING'
            . ' RETURNING *, "dueAt" <= ' . self::NOW . ' AS "dueNow"',
            Enum::FETCH_ASSOC,
            [
                $job->dueAt(),
                create_guid(),
                $job->lane(),
                $job->kind(),
                $job->priority(),
                // A NULL grace leaves expectBy empty: only an expected timer is checked by the overdue view.
                $job->expected() ? $this->config->overdueTimerGraceSeconds() : null,
                $job->maxAttempts() ?? $this->config->retry($job->kind())->maxAttempts(),
                $job->idempotencyKey(),
                $job->concurrencyKey(),
                $job->runId(),
                $job->stepId(),
                $job->payload(),
                $job->traceparent(),
            ]
        );

        return $row ?: null;
    }

    /**
     * Lease up to a batch of the lane's jobs. Candidates of a key at its cap are skipped and the next candidates read,
     * so a backlog of one key does not hold back the rest of the lane. Each read sees this claim's own leases, so the
     * caps count them.
     *
     * @param string $lane
     * @param string $worker
     * @param int $batch
     * @return array[] The leased jobs, in claim order
     */
    private function fill(string $lane, string $worker, int $batch): array
    {
        $jobs = [];
        $skipped = [];
        for ($round = 0; $round < self::CLAIM_ROUNDS && count($jobs) < $batch; $round++) {
            $wanted = $batch - count($jobs);
            $candidates = $this->candidates($lane, $wanted, $skipped);
            $chosen = $this->choose($candidates);
            array_push($jobs, ...$this->lease($chosen, $worker));
            if (count($candidates) < $wanted) {
                break;
            }
            array_push($skipped, ...array_values(array_diff(array_column($candidates, 'id'), $chosen)));
        }

        return $jobs;
    }

    /**
     * The due jobs of the lane this claim may lock, in claim order.
     *
     * @param string $lane
     * @param int $batch
     * @param string[] $skipped Ids already read and passed over by this claim
     * @return array[] id and concurrencyKey of each
     */
    private function candidates(string $lane, int $batch, array $skipped): array
    {
        return $this->db->fetchAll(
            self::CLAIM_CANDIDATES,
            Enum::FETCH_ASSOC,
            [
                $lane,
                json_encode((object) $this->config->concurrencyCaps()),
                $this->config->defaultConcurrencyCap(),
                json_encode($skipped),
                $batch,
            ]
        );
    }

    /**
     * The ids of the candidates to lease: every job without a concurrency key, and the jobs of a key this claim holds
     * the lock of, as many as the key's cap leaves room for.
     *
     * @param array[] $candidates
     * @return string[]
     */
    private function choose(array $candidates): array
    {
        $keys = array_values(array_unique(array_filter(array_column($candidates, 'concurrencyKey'), function ($key) {
            return $key !== null && $key !== '';
        })));
        $room = $this->room($this->lockKeys($keys));

        $chosen = [];
        foreach ($candidates as $candidate) {
            $key = $candidate['concurrencyKey'];
            if ($key === null || $key === '') {
                $chosen[] = $candidate['id'];
            } elseif (($room[$key] ?? 0) > 0) {
                $room[$key]--;
                $chosen[] = $candidate['id'];
            }
        }

        return $chosen;
    }

    /**
     * Take the transaction-scoped lock of each concurrency key no other claimer holds.
     *
     * @param string[] $keys
     * @return string[] The keys locked
     */
    private function lockKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT k FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS k'
            . ' WHERE pg_try_advisory_xact_lock(hashtext(? || k))',
            Enum::FETCH_ASSOC,
            [json_encode($keys), self::CHANNEL . '.concurrency:']
        );

        return array_column($rows, 'k');
    }

    /**
     * How many more jobs of each locked key may be leased: its cap less the jobs leased now. Counted after the keys
     * are locked, so the count sees every lease another claimer committed.
     *
     * @param string[] $keys
     * @return int[] key => room
     */
    private function room(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $leased = [];
        $rows = $this->db->fetchAll(
            'SELECT "concurrencyKey" AS k, COUNT(*) AS n FROM jobs WHERE status = \'leased\''
            . ' AND "concurrencyKey" IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb))) GROUP BY "concurrencyKey"',
            Enum::FETCH_ASSOC,
            [json_encode($keys)]
        );
        foreach ($rows as $row) {
            $leased[$row['k']] = (int) $row['n'];
        }

        $room = [];
        foreach ($keys as $key) {
            $room[$key] = $this->config->concurrencyCap($key) - ($leased[$key] ?? 0);
        }

        return $room;
    }

    /**
     * Lease the chosen jobs to the worker, counting an attempt for each.
     *
     * @param string[] $ids In claim order
     * @param string $worker
     * @return array[] The leased jobs, in claim order
     */
    private function lease(array $ids, string $worker): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'UPDATE jobs SET status = \'leased\', "leaseOwner" = ?,'
            . ' "leaseExpiresAt" = ' . self::NOW . ' + make_interval(secs => CAST(? AS int)), attempts = attempts + 1'
            . ' WHERE id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb))) AND status = \'queued\''
            . ' RETURNING *',
            Enum::FETCH_ASSOC,
            [$worker, $this->config->leaseSeconds(), json_encode($ids)]
        );
        $order = array_flip($ids);
        usort($rows, function ($a, $b) use ($order) {
            return $order[$a['id']] - $order[$b['id']];
        });

        return $rows;
    }

    /**
     * Wake the lane's workers when the transaction commits.
     *
     * @param string $lane
     * @return void
     */
    private function notify(string $lane): void
    {
        $this->db->fetchOne('SELECT pg_notify(?, ?)', Enum::FETCH_ASSOC, [self::CHANNEL, $lane]);
    }

    /**
     * @param string $lane
     * @return void
     * @throws \InvalidArgumentException
     */
    private function requireOpenLane(string $lane): void
    {
        if (!$this->config->isOpenLane($lane)) {
            throw new \InvalidArgumentException("Jobs cannot be queued or claimed on the lane '{$lane}'.");
        }
    }
}
