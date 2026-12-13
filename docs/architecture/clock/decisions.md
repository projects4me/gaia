# Clock decisions (Gaia)

Agreed decisions for Gaia's clock: schedules kept as data, how they fire and
what a fire after an outage runs.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | Schedules as data, their `schedule.fire` jobs and misfire policies |
| Primary code | `app/metadata/model/Schedule.php`, `core/libs/clock/Schedules.php`, `core/libs/clock/ScheduleFiring.php`, `core/libs/clock/ScheduleFireJobs.php`, `core/libs/clock/ScheduleDefinition.php`, `core/libs/clock/ScheduleStore.php`, `core/libs/clock/MisfirePolicy.php`, `core/libs/runtime/handlers/ScheduleFireHandler.php` |

---

## How to use this file

- Add a new decision whenever clock or schedule behaviour is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — A schedule is a row plus its next occurrence as one live `schedule.fire` job

| | |
|---|---|
| Status | Accepted (agaia-5670) |
| Decision | A schedule is data (PP-004): a `Schedule` row (`schedules`: unique `name`, `ownerType` system, workflownode or integration, `ownerId`, `workspaceId`, a cron `expression` read in an IANA `timezone` or `intervalSeconds`, the work's `jobKind`, `lane` and `payload` (a JSON object), `status` active, paused or disabled, `nextDueAt`, `misfirePolicy`). Its next occurrence is always one live job of kind `schedule.fire` on the internal lane, due at `nextDueAt`, with the payload `scheduleId` and `slot` and the idempotency key `schedule:<id>:<slot ISO>` (`ScheduleFireJobs`). `Schedules` runs inside the caller's transaction and locks the row first: `upsert` defines a schedule by name (a new one starts active; an active one whose expression, interval or timezone changed has its fire job cancelled and a new one queued for its next occurrence), `activate` computes `nextDueAt` with `ScheduleOccurrences` from now and queues its fire job (an active schedule is left as it is), and `pause` and `disable` cancel the fire job of `nextDueAt` through `JobQueue::cancelLive` and clear `nextDueAt`. The worker runs `schedule.fire` with `ScheduleFireHandler`, which hands it to `ScheduleFiring` in the job's transaction: it locks the row, does nothing when the schedule is gone, not active, or its `nextDueAt` is not the job's slot, and otherwise applies the misfire policy (D-002), queues one job per slot to run (the schedule's kind, lane and payload plus `slot`, idempotency key `<name>:<slot>`), queues the next slot's fire job and sets `nextDueAt` to it. The model is internal: no controller, route or ACL. |
| Why | A schedule that renews itself in the same transaction as its work can never silently stop: either the work and the next fire job commit together with the fire job's success, or none of them does and the fire job is retried. Keying the fire job by schedule and slot lets pause and disable find it from the row they hold, without a read, and the queue's live-key uniqueness refuses a second fire job for a slot. Locking the row orders a fire against a pause or an expression change: the later one sees the other's result, so the schedule never ends with two live fire jobs or none. The slot check makes a repeated or stale fire a no-op, since `nextDueAt` has already moved on. |
| Consequences | An active schedule has exactly one live `schedule.fire` job through firing, pause and resume, and expression changes. A paused schedule resumes from the first occurrence after its activation; the slots it missed while paused are not run. A cron expression that never matches cannot be activated; if a fire finds no next occurrence, `nextDueAt` is cleared and the schedule stops firing while still active. Work handlers must accept `slot` in their payload. Comparing a slot with now uses the worker's clock, while due jobs are picked by the database clock; the two run on the same host. System schedules and their sync, workflow schedules and the overdue view are later issues. |

### D-002 — A fire after an outage runs what its misfire policy says

| | |
|---|---|
| Status | Accepted (agaia-5670) |
| Decision | When a fire job runs late (a later slot has already passed), `MisfirePolicy` decides what runs: `fire_once` (the default) runs the late slot once and continues from the first slot after now; `fire_all` runs every missed slot, at most `runtime.schedules.fireAllMax` (100 by default, `RUNTIME_SCHEDULE_FIRE_ALL_MAX`) in one fire, and continues from the slot after the last one run, so the next fire job is due at once when slots remain; `skip` runs nothing late and continues from the first slot after now. A schedule defined without a policy gets `runtime.schedules.misfirePolicy` (`RUNTIME_SCHEDULE_MISFIRE_POLICY`, `fire_once` when unknown), read through `RuntimeConfig`. |
| Why | Most periodic work catches up on its own (one run is enough), some counts slots (each must run) and some is pointless when late. A cap keeps a long outage of a fast schedule from queuing an unbounded burst in one transaction (PP-013: limits are configuration). |
| Consequences | The policy is stored on each schedule when it is defined, so changing the configured default does not change existing schedules. |
