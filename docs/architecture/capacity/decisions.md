# Capacity decisions (Gaia)

Agreed decisions for capacity estimation: projecting the load a workflow would add from its trigger history, its
cost per run, the server's baseline, the current usage and its connectors' rate limits, and the verdict shown at
activation (PP-018, Gaia doc *Process Platform — Reliability, capacity and dry run*, §6). The inputs it reads are
recorded in the Runtime decisions (event rates, cost profiles, calibration).

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The capacity estimate of a workflow's draft or version and its verdict |
| Primary code | `core/libs/capacity/CapacityEstimator.php`, `core/libs/capacity/TriggerRate.php`, `core/libs/capacity/RunCost.php`, `core/libs/capacity/CapacityBaseline.php`, `core/libs/capacity/CurrentUsage.php`, `core/libs/capacity/ConnectorQuotas.php`, `core/libs/capacity/CapacityVerdict.php`, `core/libs/limits/LimitCatalog.php` |

---

## How to use this file

- Add a new decision whenever how capacity is estimated or judged is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — The estimate projects a graph's runs at the peak UTC hour onto each lane, quota and the write rate; the worst check decides

| | |
|---|---|
| Status | Accepted (agaia-5858, PP-018) |
| Decision | `CapacityEstimator::estimate(workflowId, versionId)` (null for the draft; a version of another workflow or an unknown workflow is an invalid-argument error) returns `{expectedRunsPerDay, peak: {hour, runs}, lanes: {<lane>: {secondsAtPeak, percentOfCapacity}}, quotas: [{connector, connectionId, callsAtPeak, limit, percent}], dbWritesPerDay, dbWritePercent, verdict, advice, notes}`. **Rate** (`TriggerRate`): each trigger node of the graph gives its average runs per UTC hour of the day, and the graph's are added up; `peak` is the busiest hour (the earliest on a tie). An event trigger reads the `Eventrate` rows of its event (the node's kind) in the workflow's workspace over the 28 days before the current hour, whatever the workflow's project scope, averaged over the days that history covers (from its first hour, at least one) so a new event is not diluted; a `schedule` trigger counts its cron's occurrences over the next 7 days (`ScheduleOccurrences`), times the projects of the workflow's scope, as each occurrence starts one run per project (none in scope: not counted, noted); an `inbound_webhook` trigger reads the webhook rows of its connection and event type; a `called` trigger, or one whose connection or cron is not valid, is not counted and noted. **Cost** (`RunCost`): the steps of the latest done `Workflowdryrun` of the same source (the version id or `draft`), joins' `arrived` records left out. Each step's milliseconds and writes are the larger of its dry-run `cost` and the `Costprofile` p95 of its node kind, and for a connector request also of `<connector>:<operation>`; a connector request counts one call on its connection. A `sub_process` step adds its called run's steps, a `loop_over` step its called runs' steps, each run standing for `items ÷ runs` items, with the items capped by the workflow's `workflow.itemsPerRun`; the calling step itself counts at its kind's profile, as its dry-run figures hold the called runs'. Each step is one job on its kind's lane (`NodeKindCatalog::laneOf`, `internal` for a kind it does not know). With no dry run, each node counts once at its profiles, a connector action one call on its named connection (noted). **Baseline** (`CapacityBaseline`): per lane, `workerSecondsPerHour` and the p95 `jobOverheadMs` of the latest done `Capacitycalibration`; a lane it did not probe, or every lane when there is none, takes the live workers × 3600 and no overhead (`CapacityMeasurements::liveWorkers`). The write rate comes from the calibration only; without one the write check is skipped (noted). **Usage** (`CurrentUsage`): the `durationMs` of the job attempts that started in the last 24 hours, by their job's lane, averaged per hour. **Checks**: a lane's `secondsAtPeak` = peak runs × (its seconds per run + its jobs per run × overhead); `percentOfCapacity` = (usage per hour + `secondsAtPeak`) ÷ capacity × 100, null when the lane has no capacity but has load. A quota compares a connection's calls at the peak with its connector's declared rate limit as calls per hour (`ConnectorQuotas`, `ConnectorLimits::rateLimit`); a connector with no limit is not listed. `dbWritePercent` = writes at the peak ÷ the calibrated writes per hour × 100. **Verdict** (`CapacityVerdict`): each check is `near` at or above `capacity.warnPercent` (70), `exceeds` above `capacity.ceilingPercent` (90) or with no capacity, else `fits`; the worst check decides. A warn level set above the ceiling is read as the ceiling. Both keys are in `LimitCatalog`, percent, 1 to 100, system layer only. An exceeded quota advises batching or scheduling off-peak, an exceeded lane raising its workers or lowering the trigger rate, exceeded writes lowering the rate or scheduling off-peak. Figures are rounded to two decimals. |
| Why | Admission must warn before a workflow overloads the server, using what was measured rather than guesses: the trigger history and schedule say how often, the dry run says what one run does and the nightly profiles correct a dry run's in-memory timings with the live p95. Judging at the peak hour, on top of what the lanes already carry, catches a workflow that fits on average but not when its events arrive. One verdict from the worst check keeps the answer at activation simple. |
| Consequences | No migration and no contract change: a library; agaia-5859 adds the resource and agaia-5860 the check at publish. Two `limits` Settings rows are seeded (empty = the defaults). The estimate is as good as its inputs: an event rate covers the whole workspace, not the workflow's scope, a dry run's path is the one its sample took, and a quota is checked per connection while a connector may share one bucket across connections of the same remote account. Schedules and current usage are in UTC hours, so a schedule's peak is compared with today's average load, not that hour's. For a workflow that already runs, the usage holds its own recent attempts, so its load is counted twice: the estimate errs high, which is the safe side for admission. The write check has no measured current write rate and compares the workflow's writes alone. Polls, backfills and workspace quotas are out of scope. |

### D-002 — A Capacityestimate resource computes the estimate in its create and returns the verdict for a workflow's draft or a version

| | |
|---|---|
| Status | Accepted (agaia-5859, PP-018) |
| Decision | `POST /api/v1/capacityestimate` with `{workflowId, workflowVersionId}` (`workflowVersionId` null or absent = the draft) runs `CapacityEstimator::estimate` synchronously (it only reads) in `capacityestimateBehavior` through `CapacityEstimateRequest` and stores the result in the row's `verdict` (JSON, with `createdUser`). `GET` reads rows back; `PUT`, `PATCH` and `DELETE` are not routed and an update is refused. Response shape of `verdict`: `{expectedRunsPerDay, peak: {hour, runs}, lanes: {<lane>: {secondsAtPeak, percentOfCapacity}}, quotas: [{connector, connectionId, callsAtPeak, limit, percent}], dbWritesPerDay, dbWritePercent, verdict: fits \| near \| exceeds, advice: [text], notes: [text]}`. A body without `workflowId` is 422; an unknown, deleted or other-workspace workflow, or a version of another workflow, is refused with a validation message on `workflowId` or `workflowVersionId`. Rights are Workflowdryrun's (Workflows D-014): `workflow.get` reads, `workflow.update` creates, a user reads the estimates they made. The `capacityEstimates` retention target deletes rows older than 30 days by `dateCreated` (`RETENTION_CAPACITY_ESTIMATES_DAYS`). |
| Why | The workflow editor shows the verdict before an admin publishes (PP-018, doc §6.2) and must not call a library. A standard resource keeps the contract, ACL and tests like every other; storing the row lets the dialog and the publish check (agaia-5860) refer to what the admin saw. |
| Consequences | Admission at publish is agaia-5860. The estimate is computed inside the request, so its cost is the estimator's queries. New table `capacity_estimates` (from the model metadata). |

---

## Changelog

| Date | Change |
|---|---|
| 2026-12-25 | D-002: the `capacityestimate` resource (agaia-5859) |
| 2026-12-18 | D-001: the capacity estimate (`CapacityEstimator`) and the `capacity.warnPercent` / `capacity.ceilingPercent` limits |
