# Limits decisions (Gaia)

Agreed decisions for the reliability limits: the one catalog of every
reliability number (timeouts, retries, backoff, circuit thresholds,
concurrency, budgets, sizes) and how its effective value is resolved (PP-013,
Gaia doc *Process Platform — Reliability, capacity and dry run*, §1 and §3).

| Field | Value |
|-------|-------|
| Status | Accepted |
| Scope | The limits catalog, its configuration, the system layer in Settings, the layered resolver and the `meta.limit` of Settings responses |
| Primary code | `core/libs/limits/LimitCatalog.php`, `core/libs/limits/LimitDefinition.php`, `core/libs/limits/LimitScope.php`, `core/libs/limits/LimitResolver.php`, `core/libs/limits/SystemLimitValues.php`, `core/libs/limits/LimitSettingValidator.php`, `core/libs/limits/LimitSettingMeta.php`, `config/limits.php`, `core/mvc/models/behaviors/settingBehavior.php`, `db/seeds/settings.sql` |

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
