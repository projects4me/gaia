# Runtime decisions (Gaia)

Agreed decisions for Gaia's durable runtime: the Postgres job queue that background work (workflow steps, timers,
connector calls, agent steps) goes through, and the workers that consume it. The design is the Gaia doc
*Process Platform — Durable runtime* (decisions PP-001, PP-002, PP-013); this file records what the code does.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The `jobs` and `job_attempts` tables, the queue boundary, retries and error classes; workers, the reaper and the admin API come later |
| Primary code | `core/libs/runtime/JobQueue.php`, `core/libs/runtime/PostgresJobQueue.php`, `core/libs/runtime/RuntimeConfig.php`, `core/libs/runtime/RetrySettings.php`, `core/libs/runtime/JobFailurePolicy.php`, `core/libs/runtime/JobError.php`, `config/runtime.php`, `app/metadata/model/Job.php`, `app/metadata/model/Jobattempt.php` |

---

## How to use this file

- Add a new decision whenever runtime behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — Jobs live in Postgres behind the JobQueue interface, queued inside the caller's transaction

| | |
|---|---|
| Status | Accepted (agaia-5636) |
| Decision | A job is a `Job` row (table `jobs`): `lane`, `kind`, `priority` (lower first), `status` (queued, leased, succeeded, failed, dead, cancelled), `dueAt`, `attempts`, `maxAttempts`, `idempotencyKey`, `concurrencyKey`, `leaseOwner`, `leaseExpiresAt`, `runId`, `stepId`, `payload` (JSON), `lastError`, `traceparent`, `createdAt`, `finishedAt`, all times UTC. Each finished attempt is a `Jobattempt` row (table `job_attempts`). Both are registered models with no route yet and `acl.users` false. Callers use the `JobQueue` interface; `PostgresJobQueue` is the only implementation, so another backend stays possible. `enqueue` takes a `NewJob` (which checks its own values) and refuses to run outside a transaction: the job commits or rolls back with the caller's write (PP-001). The partial unique index `jobs_live_idempotencyKey` (status queued or leased) makes a second enqueue of a live key a no-op that returns the live job (`INSERT … ON CONFLICT DO NOTHING`, which leaves the caller's transaction usable); a finished key can be queued again. A job due now notifies the channel p4m_jobs with its lane as the payload, delivered when the caller commits. `succeed` also needs the caller's transaction, so a handler's writes and the job's completion commit together; `renewLease`, `release` (back to queued, the attempt given back, the lane notified) and `cancel` stand alone, and each checks the lease owner. Every limit is in `config/runtime.php`, read from the environment (PP-013): open lanes (dispatcher, internal, external, agent, bulk; interactive is reserved and refused until PP-006 is built), lease 60 s, batch 10, concurrency caps by key prefix (longest prefix wins, default 1) and time budgets by kind (default 60 s). |
| Why | PP-002 puts the queue in Postgres, which Gaia already runs and which can claim concurrently with `FOR UPDATE SKIP LOCKED`. Queuing in the caller's transaction means a job exists if and only if the change that caused it committed. An idempotency key unique among live jobs only lets a replay of a finished job (manual replay, rt-retry) reuse its key. |
| Consequences | Partial indexes needed a migration fix: `createTable()` has no predicate, so a new table's partial index was built over every row. `Migration::prepareTableDefinition` now leaves partial indexes to the handler, which builds them with their `WHERE` after the table, and `syncMultiColumnIndex` replaces an index of the metadata name whose partial-ness differs (this also repairs `chat_rooms_projectId_directKey` on databases created from scratch). Retries, error classes and dead jobs are D-003; the worker process and LISTEN loop (rt-worker), expired leases (rt-reaper), the admin resource (rt-jobs-api) and cleanup are later issues. |

### D-002 — A claim is one short transaction; concurrency caps are kept with a per-key advisory lock

| | |
|---|---|
| Status | Accepted (agaia-5636) |
| Decision | `PostgresJobQueue::claim(lane, worker, batch)` runs its own transaction (it refuses to run inside one). The candidate query `CLAIM_CANDIDATES` is section 4.1's select: queued jobs of the lane with `dueAt` now or earlier, by `priority` then `dueAt`, `FOR UPDATE SKIP LOCKED`, `LIMIT batch`, served by the partial index `jobs_claim` (lane, priority, dueAt where status is queued). It already skips keys whose leased count it sees at the cap. For the concurrency keys among the candidates it then takes a transaction-scoped advisory try-lock on the name p4m_jobs.concurrency: plus the key; a key another claimer holds is skipped, like a locked row. A fresh count of each locked key's leased jobs, a new snapshot taken after the lock, leaves room for cap minus leased jobs, and one `UPDATE … RETURNING *` leases the chosen jobs (lease owner, `leaseExpiresAt` = now + lease, `attempts` + 1). When candidates were passed over for a key at its cap, the claim reads the next candidates (excluding those it passed over, and counting its own leases) until the batch is full, the lane has no more due jobs, or 4 reads were made. The commit releases the key locks. |
| Why | A count of leased jobs alone cannot hold a cap: two claimers running at once both see the other's lease uncommitted and both lease. Locking each key for the rest of the claim, and counting after the lock, means every lease that counts is committed and visible. The lock is a try-lock, so claimers never wait on each other, as with `SKIP LOCKED`. Filtering in the candidate query keeps jobs of a key at its cap from filling the batch; reading on past the ones passed over in the same claim keeps a backlog of one key from holding back the rest of the lane. |
| Consequences | A claim may still return fewer jobs than the batch when a long backlog of keys at their cap outlasts its reads; the worker claims again on its next signal. Jobs without a key take no advisory lock. Workers on the same lane contend only for the rows and keys they both want. |

### D-003 — A failed attempt is retried or made dead by its error class, with full-jitter backoff inside a 24 h window

| | |
|---|---|
| Status | Accepted (agaia-5638) |
| Decision | A handler signals how it failed with a `JobError`: `RetryableJobError` (timeouts, connection resets, 5xx, 408, 425), `RateLimitedJobError` (429 with Retry-After in seconds or as an HTTP date in any of its three forms), `NonRetryableJobError` (400, 404, 422, mapping errors) or `NeedsAttentionJobError` (a third party's 401 or 403); `JobError::fromHttpStatus` maps a response's status (any other 4xx is not retryable; a 429 without Retry-After is retryable). Any other Throwable is retryable. `JobQueue::fail(jobId, worker, startedAt, error)` runs in its own transaction (after the handler's was rolled back): it locks the job the worker holds and asks `JobFailurePolicy` for the next state. Retryable: queued again with `dueAt` = now + a wait drawn evenly between 0 and min(base × factor^(attempt − 1), ceiling) (full jitter), unless the job has used its `maxAttempts` or that `dueAt` falls past the window from its first attempt, then dead. Rate limited: queued at the Retry-After time, never sooner than the backoff base (so `Retry-After: 0` cannot spin a job), and the attempt given back (`attempts` − 1), so it does not count towards `maxAttempts`; dead only when that time is past the window; a Retry-After that cannot be read is retryable. Not retryable or needs attention: dead at once. A dead job gets `finishedAt` and keeps `leaseOwner`; a queued one clears it. Either way the job's `lastError` and a `Jobattempt` row (outcome failed or rate_limited, `errorClass`, `error`, `durationMs`, `startedAt`) keep the error: a `JobError`'s message, any other Throwable's class and message, invalid UTF-8 replaced, NUL bytes removed and cut to 8 KB. The lane is notified when the retry is due at once. The numbers are the `retry` entry of `config/runtime.php` (PP-013): base 2 s, factor 2, ceiling 900 s, `maxAttempts` 8, window 86400 s, each overridable by kind (`RUNTIME_RETRY_BY_KIND`; an invalid value falls back to the configured one, and the defaults live only in `RetrySettings`); `RuntimeConfig::retry(kind)` returns them as `RetrySettings`. A job queued without its own `maxAttempts` takes its kind's at enqueue. |
| Why | Section 3.3 and 4.4 of the design make jobs at-least-once with retries decided by error class: what may pass on its own is retried, what cannot (or needs a person) stops at once so it is not hammered. Full jitter spreads retries of many jobs failing together. A rate limit is the third party asking us to wait, not a failure, so it does not use up attempts; the window still bounds it. Keeping the decision in `JobFailurePolicy` (one reason to change: the retry rules) leaves the queue to state changes and SQL. The window counts from the first attempt row, so a job that waited long in the queue still gets its retries. |
| Consequences | A rate-limited attempt's row has the same `attempt` number as the attempt that follows it, so `(jobId, attempt)` must stay non-unique on `Jobattempt`. The worker (rt-worker) calls `fail` with what the handler threw; circuit breakers and budgets (Reliability) and business-error paths (BPM) are out of scope. |

## Open questions

Track unsettled policy here. Do not generate tests from these until accepted.

- Whether `succeeded`, `cancelled` and `dead` jobs keep `leaseOwner` (today it is kept as who ran the job; `leaseExpiresAt` is cleared).

## Change log

| Date | Change |
|------|--------|
| 2026-12-13 | D-003: error classes, JobFailurePolicy and JobQueue::fail; retry settings by kind; maxAttempts from the kind's configuration |
| 2026-12-13 | D-001: jobs and attempts tables, the JobQueue boundary and its configuration; partial indexes built with their predicate on new tables. D-002: claim with SKIP LOCKED and per-key advisory locks for concurrency caps |
