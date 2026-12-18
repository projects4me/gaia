# Limits decisions (Gaia)

Agreed decisions for the reliability limits: the one catalog of every
reliability number (timeouts, retries, backoff, circuit thresholds,
concurrency, budgets, sizes) and how its effective value is resolved (PP-013,
Gaia doc *Process Platform — Reliability, capacity and dry run*, §1 and §3).

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The limits catalog, its configuration, the system layer in Settings, the layered resolver, the `meta.limit` of Settings responses and the `limits` overrides on connections, workflows and workspaces with their `meta.effectiveLimits` |
| Primary code | `core/libs/limits/LimitCatalog.php`, `core/libs/limits/LimitDefinition.php`, `core/libs/limits/LimitScope.php`, `core/libs/limits/LimitResolver.php`, `core/libs/limits/SystemLimitValues.php`, `core/libs/limits/LimitSettingValidator.php`, `core/libs/limits/LimitSettingMeta.php`, `core/libs/limits/LimitOverrides.php`, `core/libs/limits/LimitOverrideValidator.php`, `core/libs/limits/RecordLimitScopes.php`, `core/libs/limits/EffectiveLimitsMeta.php`, `core/mvc/models/behaviors/limitsBehavior.php`, `config/limits.php`, `core/mvc/models/behaviors/settingBehavior.php`, `db/seeds/settings.sql` |

---

## How to use this file

- Add a new decision whenever how limits are defined or resolved is agreed or changed.
- Mark open questions separately so they are not treated as settled policy.

---

## Architecture decisions

### D-001 — One catalog, layered values capped by a system maximum, Settings as the system layer

| | |
|---|---|
| Status | Accepted (agaia-5809, PP-013) |
| Decision | Every reliability setting is a `LimitDefinition` in `LimitCatalog`: a dotted key (e.g. `external.totalTimeoutSeconds`), a unit (`seconds`, `minutes`, `milliseconds`, `count`, `bytes`, `percent`, or `factor`, the only one that takes fractions), the documented default, a minimum, the system maximum (none for `queue.ceiling`) and the layers that may override it. `config/limits.php` lets the environment set another default (`LIMIT_<KEY>`, e.g. `LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS`) and maximum (`LIMIT_<KEY>_MAX`); a default above the maximum is lowered to it. The system layer is one `Setting` row per key in the group `limits` (seeded empty: empty means the config default); `settingBehavior` refuses a save that is not a number of the key's unit within its minimum and maximum (`LimitSettingValidator`, HTTP 422). `LimitResolver::effective(key, LimitScope)` takes the config default, then the Settings row, then in order the connector default, the workspace, the connection, the workflow and the job kind override that the caller passes in the scope; a layer counts only when the key allows it and its value is valid, and the result is capped by the maximum. The Settings values are cached per process for 30 s (`SystemLimitValues`), and a save drops the cache of the process that made it; other processes see the change within 30 s. Every `limits` row in a Settings response carries `meta.limit` {unit, default, minimum, maximum, overridableBy, effective}, where `effective` is the system value the row gives. |
| Why | The right values depend on the server, the remote system and the workspace, and must be tuned without a release; caps keep overrides from undoing the protection, and one catalog documents every number, its default, its maximum and who may change it. Settings already has an admin API, ACL and audit, so it serves as the system layer without a new resource. The 30 s cache keeps workers from reading Settings on every job while still picking up a change without a restart. |
| Consequences | The keys allowed per layer follow the doc's §3 "Overridable by" column; every key also allows `system`. `connection.concurrency` is overridable by the connection only, so a connector's `concurrencyPerConnection` is not a layer of it. Two values are not in the doc and were chosen here: the backpressure web p95 target `backpressure.webP95Ms` (default 1000 ms, maximum 60000 ms) and the backoff factor's maximum (10). The existing limits (`RetrySettings`, `CascadeLimits`, `HttpLimits`, `ConnectorLimits`) still read their own config; later issues move them onto the resolver, and the override fields on connections, workflows and workspaces come in agaia-5810. |

### D-002 — Connection, workflow and workspace overrides live on the records, changed only by a workspace admin

| | |
|---|---|
| Status | Accepted (agaia-5810, PP-013) |
| Decision | `Integrationconnection`, `Workflow` and `Workspace` each have a nullable text field `limits`: a JSON object of limit key => number, the record's override layer (`connection`, `workflow`, `workspace`). `limitsBehavior` checks it on every save (`LimitOverrideValidator`): an object, every key in the catalog and allowed for that layer, every value a JSON number of the key's unit within its minimum and maximum (the range rule of `LimitSettingValidator`); otherwise HTTP 422 with the key named. It stores the object with its keys sorted, and null when empty. Setting, changing or clearing it needs `workspace.update` (403, as Workflows D-005 for the kind), on top of the record's own update permission; a save that leaves the object as it was passes, so other fields still save. `LimitScope::forConnection`, `forWorkflow` and `forWorkspace` build a scope from the records (a connection's scope adds its connector's `limits()` and its workspace, a workflow's its workspace); an unreadable stored value reads as no override. Every response of those three controllers adds `meta.effectiveLimits` {key => effective value} to each resource of their type, for every key the layer may override (`EffectiveLimitsMeta`, records and workspaces loaded in one query each through `RecordLimitScopes`). |
| Why | A workspace admin already owns these records, so keeping the override on them needs no new resource, route or ACL, and the existing audit records every change. Requiring `workspace.update` keeps a workflow member, who may edit the workflow, from raising the limits that protect the workspace. The effective values next to each override let the UI show what applies without repeating the resolver. |
| Consequences | String values (`"50"`) are refused although the system layer takes them, because the override is JSON and its numbers are typed. Nothing reads the overrides yet: the existing limits move onto the resolver in agaia-5811, and per-connection and per-workspace concurrency in agaia-5814. A workflow's effective values do not include a connection's override, since a workflow may call several connections. |

### D-003 — The existing limits resolve through the catalog; their old environment variables are the config layer

| | |
|---|---|
| Status | Accepted (agaia-5811, PP-013) |
| Decision | Retry and backoff (`RuntimeLimitValues` into `RuntimeConfig::fromSettings`), the lease, the job time budgets, the loop item cap, the connection concurrency cap, the outbound HTTP timeouts and response cap (`HttpLimits`) and the chain depth and budget (`CascadeLimits`) read `LimitResolver`. `config/limits.php` maps each old variable (`RUNTIME_*`, `INTEGRATIONS_HTTP_*`, `WORKFLOW_MAX_CHAIN_DEPTH`, `WORKFLOW_CHAIN_BUDGET`) as the config layer when its `LIMIT_<KEY>` is unset; the duplicated defaults are removed from `config/runtime.php`, `config/integrations.php` and `config/workflows.php`. |
| Why | Settings and the overrides must apply to what the system actually does, and every default must be the doc's §3 value in one place. |
| Consequences | Behaviour does not change: `config/limits.php` keeps the values the limits had (`$limitsKept`: timeouts and time budgets, lease and backoff ceiling with maxima of 60 s / 86400 s) over the documented §3 values; the environment or a Settings row moves them to §3 or elsewhere. The outbound response cap is a key of its own, `external.responseBytes` (5 MB, maximum 20 MB, connector layer; not in §3), so it no longer shares `inbound.payloadBytes`, the webhook body cap. `LoopOver` resolves `workflow.itemsPerRun` with the running workflow's and its workspace's overrides (`RecordLimitScopes`). `CascadeLimits::maxDepth/chainBudget($scope)` accept a scope that no caller passes yet, so they read the system value until agaia-5812. Per-connection and per-workspace concurrency waits for agaia-5814. A legacy `RUNTIME_RETRY_LIMIT_MAX_*` variable now also caps the default. |

### D-004 — A workflow's runs-per-hour and processing-time budgets refuse new runs when exceeded

| | |
|---|---|
| Status | Accepted (agaia-5812, PP-013) |
| Decision | `WorkflowBudget::refusal(workflowId)` answers whether a workflow may start a run now: `budget_runs` when it created `workflow.runsPerHour` runs in the last hour, `budget_time` when the `durationMs` of its steps that finished in the last 12 h add up to `workflow.processingMinutesPer12h`, else none. Both limits resolve with the workflow's and its workspace's overrides (`RecordLimitScopes`). `EventRunStarter` (events and schedule slots) and `SubProcessCall::run` (sub-processes), `LoopProgress` (each next loop child) and `InboxRunStarter` (webhook deliveries) check it after the chain rules; a refused start writes no run and is logged as `workflow run refused` with the reason, like the chain rules. Runs in flight finish. Two indexes serve the queries: `workflow_runs` on workflowId and dateCreated, and `workflow_run_steps` on finishedAt and runId. |
| Why | One runaway workflow must not use the capacity of the others; refusing at the start leaves running work alone. |
| Consequences | Like `ChainBudget` the counts are taken before the run is written, so parallel dispatchers may overshoot by their number. A refused event is not retried: the trigger is dropped, as for the chain budget. Deleted runs count in the hour. A sub-process refusal fails the calling step with the reason in its message. Notifying admins, UI and per-workspace quotas are out of scope. |
