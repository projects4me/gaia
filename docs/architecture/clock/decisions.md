# Clock decisions (Gaia)

Agreed decisions for Gaia's clock: schedules kept as data, how they fire and
what a fire after an outage runs.

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | Schedules as data, their `schedule.fire` jobs and misfire policies; workflow schedule triggers; overdue expectations |
| Primary code | `app/metadata/model/Schedule.php`, `core/libs/clock/Schedules.php`, `core/libs/clock/ScheduleFiring.php`, `core/libs/clock/ScheduleFireJobs.php`, `core/libs/clock/ScheduleDefinition.php`, `core/libs/clock/ScheduleStore.php`, `core/libs/clock/MisfirePolicy.php`, `core/libs/runtime/handlers/ScheduleFireHandler.php`, `app/metadata/model/Runtimeoverdue.php`, `core/libs/clock/OverdueExpectations.php`, `core/libs/clock/OverdueViewSettings.php`, `core/libs/meta/ViewSql.php`, `core/libs/clock/ScheduleSync.php`, `core/libs/workflows/WorkflowSchedules.php`, `core/libs/workflows/ScheduleTriggerEvents.php` |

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
| Consequences | An active schedule has exactly one live `schedule.fire` job through firing, pause and resume, and expression changes. A paused schedule resumes from the first occurrence after its activation; the slots it missed while paused are not run. A cron expression that never matches cannot be activated; if a fire finds no next occurrence, `nextDueAt` is cleared and the schedule stops firing while still active. Work handlers must accept `slot` in their payload. Comparing a slot with now uses the worker's clock, while due jobs are picked by the database clock; the two run on the same host. Workflow schedules are D-005. |

### D-002 — A fire after an outage runs what its misfire policy says

| | |
|---|---|
| Status | Accepted (agaia-5670) |
| Decision | When a fire job runs late (a later slot has already passed), `MisfirePolicy` decides what runs: `fire_once` (the default) runs the late slot once and continues from the first slot after now; `fire_all` runs every missed slot, at most `runtime.schedules.fireAllMax` (100 by default, `RUNTIME_SCHEDULE_FIRE_ALL_MAX`) in one fire, and continues from the slot after the last one run, so the next fire job is due at once when slots remain; `skip` runs nothing late and continues from the first slot after now. A schedule defined without a policy gets `runtime.schedules.misfirePolicy` (`RUNTIME_SCHEDULE_MISFIRE_POLICY`, `fire_once` when unknown), read through `RuntimeConfig`. |
| Why | Most periodic work catches up on its own (one run is enough), some counts slots (each must run) and some is pointless when late. A cap keeps a long outage of a fast schedule from queuing an unbounded burst in one transaction (PP-013: limits are configuration). |
| Consequences | The policy is stored on each schedule when it is defined, so changing the configured default does not change existing schedules. |

### D-003 — Overdue expectations are derived from the rows that hold the promises, in one view

| | |
|---|---|
| Status | Accepted (agaia-5673) |
| Decision | Every time-based promise of the runtime is checked from the row that already holds it (PP-005), through the view `runtime_overdue` (model `Runtimeoverdue`; columns kind, subjectType, subjectId, workspaceId, expectedBy, detail), not from a table of expectations. Its kinds: `schedule.fire`, an active schedule whose `nextDueAt` is more than the schedule grace ago or that has no live fire job for its `nextDueAt` (D-001); `timer.fire`, a queued job whose `expectBy` has passed (a claimed timer has run; a stuck run is a `job.lease`); `job.lease`, a leased job whose lease expired more than the lease grace ago; `clock.tick`, a `clock_state` row whose last tick is older than 3 times its interval; `worker.heartbeat`, a worker not stopped whose `lastSeenAt` is older than `runtime.heartbeatDeadlineSeconds`. `expectBy` is a nullable job column that the queue sets to `dueAt` plus `runtime.overdue.timerGraceSeconds` when the job is queued with the `NewJob` option `expected` (timers with business meaning); a failed attempt clears it (the timer ran; its retry is not a new promise), and other jobs leave it empty. The graces are configuration (`runtime.overdue.*`, 60 s by default; PP-013): the view model names `OverdueViewSettings` as its `viewSettings`, and the migration fills the `{{name}}` placeholders of its SQL with those whole numbers (`ViewSql`) each time it rebuilds the view. Partial indexes keep every branch on live rows: jobs `live_expectBy` and `leased_leaseExpiresAt`, schedules `active_nextDueAt`, workers `running`, and the fire job lookup through `live_idempotencyKey`. `workspaceId` is the schedule's, or a job's through its run (the workflow's, else the project's). `OverdueExpectations` counts the rows by kind. |
| Why | A promise that carries its own check costs no extra write, cannot exist without its check (the two are the same row) and needs no cleanup or retention: when the promise is met or the row is gone, so is the overdue row. The cost moves to the outside checker, one query a minute through partial indexes, sized by live work rather than history. Filling the graces in at migrate time keeps the view a plain view that any reader (a resource, a watchdog, psql) can query without setting anything first. |
| Consequences | A change to the schedule or lease grace or the heartbeat deadline takes effect at the next migrate, which rebuilds every view; the timer grace applies to timers queued after the change. A failed expected timer (counted, rate limited or dead) drops out of `timer.fire`: the timer did run, and its retries are the failure policy's business (attempts, dead jobs), not a new time promise. A job can be both a `timer.fire` and a `job.lease`. Reading the view, scoping it by workspace and alerting on it are later issues; `run.wait` deadlines are covered once they become timer jobs. |

### D-004 — The overdue view is a read-only resource for the observability service

| | |
|---|---|
| Status | Accepted (agaia-5674) |
| Decision | `GET /api/v1/runtimeoverdue` (list and get, nothing else) serves the `runtime_overdue` view (D-003) through the model `Runtimeoverdue`, which has no write behaviours. Its ACL opts in the service kind `observability` (`acl.service`, get; D-066) and closes users (`acl.users` false): the watchdog reads the overdue expectations through Gaia, never from the database (PP-005). `observability` is a service kind in `config/serviceclients.php` with the scope `runtimeoverdue.get` (and `serviceclient.rotate`), so an observability client gets a client-credentials token like any kind. The `kind` query parameter filters as on any resource. |
| Why | Gaia owns every authorization decision; the same resource is the path for showing users their own overdue schedules later, under Gaia's ACL, without a second read path. |
| Consequences | Every other caller (users, agents, other service kinds) gets 403. Access for users, scoped by workspace, is a later product issue; Grafana configuration belongs to the clock-watchdog work. |

### D-005 — A workflow's schedule trigger owns a Schedule; its slots reach the dispatcher as outbox rows

| | |
|---|---|
| Status | Accepted (agaia-5679) |
| Decision | Each live schedule trigger node of an Active workflow owns one Schedule (D-001): name `workflow:<workflowId>:<nodeId>`, owner type `workflownode`, owner the node, the workflow's `workspaceId`, the node's `config.cron` read in its optional `config.timezone` (an IANA name; UTC when empty) with its optional `config.misfirePolicy` (`fire_once`, `fire_all` or `skip`; the configured default when empty), job kind `workflow.schedule.start` on the internal lane and the payload `workflowId` and `nodeId` (`WorkflowSchedules`). `NodeConfigRules` checks both settings, so a bad one is a 422 on the node. `WorkflowSchedulesComponent` on the Workflow controller brings the workflow's schedules in line inside the save's transaction (`ScheduleSync::syncWithin`, limited to the workflow's name prefix): activating it (a new version) defines and activates one schedule per node and disables those of nodes it no longer has; disabling it disables them all. At worker start `ScheduleSync::syncAll` syncs the system registry and then every Active workflow's schedules (a `ScheduleSource` each), in a transaction of its own each, so workflows already Active get their schedules and workflows deleted since lose theirs. A slot runs `WorkflowScheduleStartHandler`, which hands it to `ScheduleTriggerEvents`: one `schedule` outbox row per project of the workflow's scope, about the trigger node (`Workflownode`), with the payload `TriggerPayload::forSchedule` builds, origin `{type: schedule, id: <schedule name>}` and an event id derived from node, slot and project. The dispatcher lane (Runtime D-005) starts the runs; for an event about a trigger node, `EventRunStarter` starts that node only. A slot whose node or workflow is no longer live raises nothing and disables its schedule. The `workflow schedule` CLI action and its runner, ScheduleTriggerRunner, are removed. |
| Why | A schedule trigger fired only when someone ran the CLI once a minute, and nothing did. As a Schedule it fires like any other timer, renews itself with its work and catches up after an outage by its misfire policy. Going through the outbox keeps one path for starting runs, with the dispatcher's idempotency: the derived event id makes a repeated slot write nothing new. Syncing in the save's transaction makes the schedules commit if and only if the activation does. |
| Consequences | An Active workflow with `*/5 * * * *` starts its runs every five minutes with workers and the clock running, and no CLI. A workflow deleted while Active keeps its schedule until its next slot or the next worker start disables it. A run's entity is the trigger node. The editor fields for timezone and misfire policy are a later Prometheus issue. |
