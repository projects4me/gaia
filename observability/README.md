# Observability chart

The self-hosted observability stack for Projects4Me (decision PP-007, Gaia doc *Process Platform — Observability*).
It is one Helm release, `observability`, in its own namespace, shared by the dev and qa environments. It is kept
apart from `helm/`, which is Gaia's own chart.

| Component | Upstream chart (pinned in `Chart.yaml`) | In-cluster address | Exposed |
|---|---|---|---|
| Metrics store | `prometheus-community/prometheus` 31.2.0 (alias `metrics-store`) | `http://metrics-store` | no |
| Loki (single binary, filesystem) | `grafana/loki` 7.7.0 | `http://loki:3100` | no |
| Grafana | `grafana/grafana` 10.5.15 | `http://grafana` | yes, see [Routing](#routing) |
| OpenTelemetry Collector (DaemonSet) | `open-telemetry/opentelemetry-collector` 0.184.3 (alias `otel-collector`, collector 0.166.0) | `observability-otel-collector.observability.svc:4317` (gRPC), `:4318` (HTTP) | no |
| Tempo (single binary, local storage) | `grafana/tempo` 1.24.4 (Tempo 2.9.0) | `http://tempo:3200` (queries), `tempo:4317` (OTLP from the collector) | no |
| Postgres exporter, one per environment (off unless enabled) | `prometheus-community/prometheus-postgres-exporter` 8.4.0 (aliases `postgres-exporter-dev`, `postgres-exporter-qa`; exporter 0.21.1) | `http://postgres-exporter-<env>` | no |

The metrics store has the OTLP receiver on (`--web.enable-otlp-receiver`), so the OpenTelemetry Collector pushes
metrics to `http://metrics-store/api/v1/otlp/v1/metrics`. Its bundled node-exporter, kube-state-metrics,
alertmanager and pushgateway are off (Grafana does the alerting), and it scrapes only itself and the
[Postgres exporters](#postgres-exporter).

Grafana gets four provisioned datasources, **Metrics store** (default), **Loki**, **Tempo** (see [Tempo](#tempo)) and
**Gaia** (Gaia's REST API through the Infinity plugin, for the [clock watchdog](#clock-watchdog)), and anonymous access
is off.

Dashboards and alert rules are kept as code, see [Dashboards and alerting](#dashboards-and-alerting).

## OpenTelemetry Collector

The collector is the single entry point for all telemetry. Every service sends OTLP to it; nothing else writes to
Loki or the metrics store.

**Sending to it (the contract for instrumentation).** In-cluster only, through a ClusterIP service; there is no
ingress and no host port:

| Protocol | Endpoint |
|---|---|
| OTLP/HTTP | `http://observability-otel-collector.observability.svc:4318` (`/v1/logs`, `/v1/metrics`, `/v1/traces`) |
| OTLP/gRPC | `observability-otel-collector.observability.svc:4317` |

For the OpenTelemetry SDKs that is `OTEL_EXPORTER_OTLP_ENDPOINT=http://observability-otel-collector.observability.svc:4318`.
The service name is fixed by `otel-collector.fullnameOverride`; don't change it. The service uses
`internalTrafficPolicy: Local`, so a pod reaches the collector on its own node (the cluster is one node).

**What it collects without app changes** (chart presets, which also bring the RBAC they need):

- `logsCollection`: container logs from `/var/log/pods` (its own logs excluded), from the end of each file on first
  start. File offsets are checkpointed (`storeCheckpoints`, a hostPath at `/var/lib/otelcol`), so a restart resumes
  where it stopped.
- `kubeletMetrics`: node, pod and container CPU, memory, filesystem and network from the kubelet, every 20 s.
- `kubernetesAttributes`: pod metadata (namespace, pod, container, deployment, …) on every log, metric and trace.

**Pipelines.** The config is set in full under `otel-collector.alternateConfig` (a subchart can't remove the
upstream defaults' jaeger, zipkin and self-scrape from `config`); the presets add their parts to it.

| Signal | Receivers | Processors | Exporter |
|---|---|---|---|
| logs | OTLP, pod logs | memory_limiter, k8s_attributes, transform/environment, transform/json-logs, groupbyattrs/service, redaction, batch | Loki, `http://loki:3100/otlp` |
| metrics | OTLP, kubelet | memory_limiter, k8s_attributes, transform/environment, redaction, batch | metrics store, `http://metrics-store/api/v1/otlp/v1/metrics` |
| traces | OTLP | memory_limiter, k8s_attributes, transform/environment, redaction, tail_sampling, batch | Tempo, `tempo:4317` (OTLP gRPC) |

- **Environment.** `transform/environment` sets the resource attribute `deployment.environment.name` from the
  namespace suffix: `gaia-dev` → `dev`, `hermes-qa` → `qa` (also `staging`, `prod`). A value the sender sets wins.
  Namespaces without such a suffix (`observability`, `kube-system`, `default`) get none: on the OVH cluster the dev
  stack still runs in `default`, so its logs and kubelet metrics carry no environment until it moves to a suffixed
  namespace. It is `deployment.environment.name`
  (the current semantic convention), the attribute the metrics store already promotes to a label.
- **JSON log lines** (Gaia, `core/libs/telemetry/JsonLogFormatter.php`). `transform/json-logs` parses a log body
  that is a JSON object: `level` becomes the OTLP severity (Loki's `detected_level`), `correlation_id` a log
  attribute (Loki structured metadata, never a label: one value per request) and `service` (`gaia-web`, `gaia-cli`)
  the record's `service.name`. `groupbyattrs/service` then moves `service.name` to a resource of its own, so it
  becomes the stream label `service_name` for the JSON lines only; Apache and PHP lines from the same container
  keep Loki's default service name. Bodies that are not JSON pass unchanged.
- **Redaction backstop** (doc section 4.2). The `redaction` processor masks with `****` the value of every log,
  metric, span and resource attribute whose key ends in `key`, `password`, `passwd`, `pwd`, `secret`, `token`,
  `passphrase`, `credential(s)`, `authorization` or `cookie`, in any case and with or without a separator:
  `password`, `db.password`, `API_KEY`, `apiKey`, `client_secret`, `clientSecret`, `access_token`. Plural keys such
  as `gen_ai.usage.input_tokens` are counts and are kept; keys like `cache.key` are masked too. It does not look inside log bodies. Services stay
  responsible for redacting first; this only catches what slips through.
- **Traces.** Tail-sampled, then sent to Tempo; see [Tempo](#tempo).
- **Memory.** `memory_limiter` is first in every pipeline, set as a share of the container limit (512 Mi): it
  refuses data above 80 % (~410 Mi) and starts dropping at 55 % (~280 Mi); senders retry. The chart sets
  `GOMEMLIMIT` to 80 % of the limit too.

**Checking it after a deploy.**

```sh
# A test log with a password attribute, from inside the cluster.
kubectl -n observability run otlp-smoke --rm -i --restart=Never --image=curlimages/curl -- \
  -s -H 'Content-Type: application/json' \
  http://observability-otel-collector.observability.svc:4318/v1/logs -d '{"resourceLogs":[{"resource":{"attributes":[
  {"key":"service.name","value":{"stringValue":"otlp-smoke"}},{"key":"k8s.namespace.name","value":{"stringValue":"gaia-dev"}}]},
  "scopeLogs":[{"logRecords":[{"body":{"stringValue":"otlp smoke test"},
  "attributes":[{"key":"password","value":{"stringValue":"hunter2"}}]}]}]}]}'
```

In Grafana Explore: `{service_name="otlp-smoke"}` on Loki shows the line with `password` = `****` and
`deployment_environment_name` = `dev`; `{k8s_namespace_name="default", k8s_deployment_name=~"gaia-dev.*"}` shows the Gaia pods' logs (on the OVH cluster;
use the release's namespace elsewhere);
`container_cpu_time_seconds_total` or `k8s_pod_memory_working_set_bytes` on the metrics store shows the kubelet
metrics.

## Tempo

Traces are stored in Tempo (single binary, blocks on its own volume) and read in Grafana through the **Tempo**
datasource. Tempo is not exposed; only the collector writes to it.

**Tail sampling.** The collector's `tail_sampling` processor holds each trace until no span of it has arrived for
`decision_wait` (10 s), then keeps it when any policy matches:

| Policy | Keeps | Value (`otel-collector.alternateConfig.processors.tail_sampling.policies`) |
|---|---|---|
| `errors` | every trace with a span whose status is Error | `status_code.status_codes: [ERROR]` |
| `slow` | every trace longer than the threshold (first span start to last span end) | `latency.threshold_ms: 2000` |
| `share-of-the-rest` | a share of all other traces, chosen by trace id | `probabilistic.sampling_percentage: 10` |

Change them in `values.yaml` or per environment. `num_traces` (5 000) caps the traces held while waiting; the oldest
are decided first when it fills. Every span of a trace must reach the same collector, which holds while the cluster is
one node (the collector service is `internalTrafficPolicy: Local`). With more nodes, add a first collector tier with
the `loadbalancing` exporter keyed on trace id.

**From a log line to its trace.** The Loki datasource has two derived fields that link to Tempo, both read from
structured metadata: `trace_id` (the OTLP record's trace id, set by an SDK that logs inside a span) and
`correlation_id` (Gaia's JSON lines; Gaia's correlation id is the trace id, `core/libs/telemetry/TraceContext.php`).
In Explore, open a log line's details and follow **View trace**. A trace the sampler dropped shows as not found.

**From a trace to its logs.** The Tempo datasource's trace-to-logs link runs
`{service_name=~".+"} | trace_id="<trace id>" or correlation_id="<trace id>"` on Loki, from a minute before the span to a
minute after it.

**Retention and size.** 7 days (`tempo.tempo.retention: 168h`) on a 10 Gi volume (`tempo.persistence.size`), both in
`values-ovh.yaml`. Tempo runs without the chart's memory ballast (`memBallastSizeMbs: 0`; 1 Gi would fill the limit).
The chart's Jaeger receivers stay on (its Service template needs them) but nothing sends to them.

**Checking it after a deploy.** A trace with an error, and a Gaia-style log line with its id, from inside the cluster:

```sh
TID=$(head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n')
kubectl -n observability run otlp-trace-smoke --rm -i --restart=Never --image=curlimages/curl -- \
  -s -H 'Content-Type: application/json' \
  http://observability-otel-collector.observability.svc:4318/v1/traces -d '{"resourceSpans":[{"resource":{"attributes":[
  {"key":"service.name","value":{"stringValue":"otlp-smoke"}}]},"scopeSpans":[{"spans":[{"traceId":"'$TID'",
  "spanId":"0000000000000001","name":"smoke","kind":2,"startTimeUnixNano":"'$(date +%s)000000000'",
  "endTimeUnixNano":"'$(date +%s)001000000'","status":{"code":2}}]}]}]}'
kubectl -n observability run otlp-log-smoke --rm -i --restart=Never --image=curlimages/curl -- \
  -s -H 'Content-Type: application/json' \
  http://observability-otel-collector.observability.svc:4318/v1/logs -d '{"resourceLogs":[{"resource":{"attributes":[
  {"key":"service.name","value":{"stringValue":"otlp-smoke"}}]},"scopeLogs":[{"logRecords":[{"body":{"stringValue":
  "{\"level\":\"error\",\"msg\":\"trace smoke\",\"service\":\"otlp-smoke\",\"correlation_id\":\"'$TID'\"}"}}]}]}]}'
echo $TID
```

After `decision_wait` and a few seconds, the trace id opens in Explore on Tempo; on Loki, `{service_name="otlp-smoke"}`
shows the line with **View trace**, and the trace's **Logs for this span** finds the line again.

## Dashboards and alerting

Both are code in this chart and load without a manual import (decision PP-007). Grafana's sidecars watch the release
namespace for ConfigMaps this chart builds; everything provisioned this way is read-only in the Grafana UI.

| What | Source | ConfigMap template |
|---|---|---|
| Dashboards (JSON, label `grafana_dashboard`) | `dashboards/*.json` | `templates/dashboards-configmap.yaml`, one ConfigMap per file |
| Alert rules, contact point, notification policy (label `grafana_alert`) | `alerting/*.yaml`, rendered with `tpl` | `templates/alerting-configmap.yaml` |

Add a dashboard by dropping its JSON (with a fixed `uid`) into `dashboards/`; add a rule to `alerting/rules.yaml`.

**Gaia request metrics (Loki recording rules).** Gaia runs under mod_php with no memory shared between requests, so
it has no metrics endpoint. It writes one JSON line per request instead (`event` `http.request`, with `method`, the
matched `route` pattern, `status` and `duration_ms`), and Loki's ruler turns those lines into series:
`rules/gaia-web.yaml`, shipped as a ConfigMap labelled `loki_rule` (`templates/loki-rules-configmap.yaml`), loaded by
Loki's rules sidecar into `/rules/fake` (the local rule store reads `<directory>/<tenant>/`, and the tenant is `fake`
while auth is off). The ruler evaluates them every minute and remote-writes the results to the metrics store
(`loki.loki.rulerConfig.remote_write`; the metrics store runs with `--web.enable-remote-write-receiver`).

| Series (metrics store) | What | Labels |
|---|---|---|
| `p4m_http_server_requests:rate1m` | requests per second over 1 minute | `route`, `method`, `status`, `deployment_environment_name` |
| `p4m_http_server_request_duration_ms:p50_5m`, `:p95_5m`, `:p99_5m` | duration quantiles (ms) over 5 minutes | `route`, `deployment_environment_name` |

**Worker job metrics (Loki recording rules).** Workers (service `gaia-cli`) have no metrics endpoint either. They log
one `job finished` line per attempt (`lane`, `kind`, `outcome`, `duration_ms`) and one `job lease expired` line per
lease the reaper takes back; `rules/gaia-workers.yaml` turns them into series. Labels are only lane, kind, outcome and
environment, never job ids. Outcomes are `succeeded`, `queued` (failed, will retry), `dead`, `released` (given back on
SIGTERM) and `lost`.

| Series (metrics store) | What | Labels |
|---|---|---|
| `p4m_jobs_finished:rate1m` | jobs finished per second over 1 minute | `lane`, `kind`, `outcome`, `deployment_environment_name` |
| `p4m_jobs_duration_ms:p50_5m`, `:p95_5m`, `:p99_5m` | attempt duration quantiles (ms) over 5 minutes | `kind`, `deployment_environment_name` |
| `p4m_jobs_retries:rate5m`, `p4m_jobs_dead:rate5m` | retried and dead attempts per second | `lane`, `kind`, `deployment_environment_name` |
| `p4m_jobs_lease_expired:rate5m` | expired leases per second | `lane`, `kind`, `deployment_environment_name` |

**Protection metrics (Loki recording rules).** Circuit transitions, rate-limit waits, workflow budget refusals,
backpressure and refused bulk enqueues each write one line with an `event` field (`circuit.transition`,
`ratelimit.wait`, `workflow.budget_refused`, `backpressure.state`, `bulk.refused`; `core/libs/telemetry/ProtectionLog.php`);
`rules/gaia-protections.yaml` turns them into series. Ids stay in the lines, never in labels.

| Series (metrics store) | What | Labels |
|---|---|---|
| `p4m_circuit_transitions:rate5m` | circuit state changes per second | `connector`, `from`, `to`, `deployment_environment_name` |
| `p4m_ratelimit_waits:rate1m` | calls that waited for their bucket per second | `connector`, `deployment_environment_name` |
| `p4m_workflow_budget_refused:rate5m` | workflow starts refused by a budget per second | `reason`, `deployment_environment_name` |
| `p4m_backpressure_on:rate5m` | backpressure samples per second while under pressure (absent when normal) | `level`, `deployment_environment_name` |
| `p4m_bulk_refused:rate5m` | bulk jobs refused at the queue ceiling per second | `deployment_environment_name` |

Alerts (group Protections): Connection disabled by the circuit, and Backpressure on (for `alerting.backpressure.for`, 15m).

Add a recording rule by adding it to `rules/gaia-web.yaml` or a new `rules/*.yaml` (plain LogQL, not rendered with
`tpl`). Recorded series start when the rule is loaded; there is no backfill.

**Dashboards**

- **Containers**: CPU, memory working set, memory against limit (%), restarts in the last 15 minutes and network in
  and out, per namespace and pod (variables `namespace`, `pod`). From the kubelet metrics, plus
  `k8s_container_restarts` and `k8s_container_memory_limit_bytes` from the collector's `clusterMetrics` preset.
- **Logs**: log volume and error-level rate (`detected_level` error, critical or fatal) per service and
  environment, and a log panel; variables `environment`, `service` and a free-text `Contains` filter.
- **Workers**: jobs finished, outcome, duration (p50, p95, p99), retries, dead jobs, lease expiries and released jobs per
  job kind, from the worker series above (variables `environment`, `lane`), and per lane the queue lag, ready, leased and dead jobs from Gaia's `runtimelane`.
- **Capacity** (`dashboards/capacity.json`, uid `p4m-capacity`): per lane the utilisation now, workers, capacity and worker seconds used in the
  last hour (Gaia's `runtimelane`: `workers`, `capacitySecondsPerHour` from the latest done calibration, else workers x 3600, `usedSecondsLastHour`,
  `utilisationPercent`), the worker time used per lane over time (`p4m_jobs_worker_seconds:sum1h`), the last done calibration (`capacitycalibration`)
  and the top 10 job kinds by worker time from the `job finished` lines (the line carries no workflow id, so workflow steps show as `workflow.step`).
- **Agents** (`dashboards/agents.json`, uid `p4m-agents`): from Talos's run metrics (`p4m_agent_runs_total`, `p4m_agent_run_duration_seconds`,
  `p4m_agent_run_tokens_total`, `p4m_agent_run_cost_usd_total`) runs per agent and outcome, failed or interrupted runs, run duration (p50, p95),
  run cost and tokens per agent and the cost per model; from Ares's GenAI metrics (`gen_ai.client.operation.duration`, `gen_ai.client.token.usage`)
  model calls per model and outcome, call duration (p50, p95) and tokens per model. Variables `environment`, `agent`, `model`. Talos has no timeout
  outcome (a budget stop is `needs_input`), Ares reports no cost, and neither reports tool calls, so none of those has a panel. Talos sends
  `deployment.environment`, which is not promoted to a label, so its series match only `All` in `environment`.
  Six more panels read Gaia's `agentblock` and `agentevent` resources through the Gaia (Infinity) datasource with the observability service client
  (Agent runtime D-001, AR-006): open blocks by class, blocks per day by class, median time blocked, escalations, retries that ended `retried_ok` vs
  `escalated`, and the top signatures of 7 days. They read up to 1000 rows and group them in Grafana; the Alerts group Agents has Agent escalations
  (more than `alerting.agentEscalations.count`, 5, `escalated` events within `alerting.agentEscalations.window`, 1h).
- **Platform health**: queue lag, ready jobs and dead jobs per lane (see [Queue watchdog](#queue-watchdog)); the runtime's overdue expectations by kind and the clock (Ticking or Stalled), from the
  [clock watchdog](#clock-watchdog)'s Gaia; Gaia request rate, 5xx rate and p95 per route (from the recorded series above), log error
  rate per service, and a log panel across services filtered by the `Correlation id` box (a prefix is enough); variable
  `environment`.

**Alert rules** (groups Containers, Telemetry, Gaia web, Runtime clock and Runtime queues, evaluated every minute; thresholds under `alerting` in
`values.yaml`). All have No data and Error state set to Alerting.

| Rule | Fires when | Values |
|---|---|---|
| Pod restarting | a container restarted more than 3 times in 15 minutes | `alerting.podRestarts.count`, `.window` |
| Container memory near its limit | working set above 90 % of the limit for 5 minutes | `alerting.memoryNearLimit.percent`, `.for` |
| Persistent volume nearly full | a PVC more than 80 % full for 5 minutes | `alerting.volumeFull.percent`, `.for` |
| No data from the collector | no kubelet metric samples for 2 minutes (the query returns nothing, which is Alerting) | `alerting.collectorSilence.window` |
| Gaia web p95 above target | a route's p95 (`p4m_http_server_request_duration_ms:p95_5m`) above 1 s for 5 minutes; no Gaia requests in 5 minutes is No data, so Alerting | `alerting.gaiaWebP95.seconds`, `.for` |
| Clock stalled | a `clock.tick` overdue row for 2 minutes (the clock missed its ticks); see [Clock watchdog](#clock-watchdog) | `alerting.clockStalled.for` |
| Expectations overdue: *kind* (one rule per kind: `schedule.fire`, `timer.fire`, `job.lease`, `worker.heartbeat`) | overdue rows of that kind for 2 minutes | `alerting.overdue.kinds`, `.for` |
| Queue lag: *lane* (one rule per lane of `alerting.queueLag.targets`) | the lane's queue lag (`runtimelane` `lagSeconds`, the age of its oldest ready job) above its target for 5 minutes. Targets: dispatcher, internal and agent 30 s, external 120 s, bulk 900 s | `alerting.queueLag.targets.<lane>`, `alerting.queueLag.for` |
| Lane utilisation: *lane* (one rule per lane of `alerting.queueLag.targets`) | the lane's `utilisationPercent` (worker seconds used in the last hour over its capacity) above 90 % for 15 minutes | `alerting.laneUtilisation.percent`, `alerting.laneUtilisation.for` |
| Dead jobs: *lane* | any job died in the lane in the last 15 minutes (`deadRecentJobs` above 0), at once | the lane list `alerting.queueLag.targets` |

**Contact point.** One email contact point, `Ops email`, is the default of the notification policy. Set the
recipients in `alerting.email.addresses` (comma-separated; rendering fails without it). Sending uses the SMTP settings
of the `grafana-smtp` secret. Links in the emails are built from Grafana's `root_url`, so they work in host and path
routing.

**Path routing.** The alerts sidecar reloads provisioning through Grafana's local API, which in path mode lives under
the prefix. Set `grafana.sidecar.alerts.reloadURL` to `http://localhost:3000/<pathPrefix>/api/admin/provisioning/alerting/reload`
(e.g. `/grafana/`) when `global.routing.mode` is `path`. Dashboards need no reload: Grafana re-reads them from disk.

**Checking after a deploy.** Dashboards *Containers*, *Logs* and *Platform health* appear under Dashboards and show
data; Alerting → Alert rules lists the rules as provisioned. The Loki ruler lists the Gaia recording rules at
`kubectl -n observability exec loki-0 -c loki -- wget -qO- localhost:3100/prometheus/api/v1/rules`, and after a
minute of Gaia traffic `p4m_http_server_requests:rate1m` answers in Explore on the metrics store. To test the silence alert, scale the collector down
(`kubectl -n observability rollout pause` is not enough; use
`kubectl -n observability patch daemonset observability-otel-collector -p '{"spec":{"template":{"spec":{"nodeSelector":{"none":"true"}}}}}'`,
and remove the patch afterwards): the *No data from the collector* alert fires within about 3 minutes.

## Clock watchdog

The watchdog checks the runtime's time-based promises from outside it (PP-005; doc *Process Platform —
Observability*, section 6): Grafana sits in a different failure domain from Gaia, Hermes and the workers, and treats
silence as an alarm. It reads Gaia's read-only `runtimeoverdue` resource (Clock D-003, D-004), never the database, so
Gaia stays the only gatekeeper.

- **Plugin.** The Infinity datasource (`yesoreyeram-infinity-datasource`, Grafana Labs, Apache-2.0), pinned in
  `grafana.grafana.ini.plugins.preinstall_sync` and installed by Grafana on start. Grafana needs grafana.com on start: if the install fails, Grafana does not
  start and the `--atomic` deploy rolls back.
- **Datasource** `Gaia` (uid `gaia`): base URL `global.watchdog.gaiaUrl` (in-cluster, required;
  `values-ovh.yaml` points at the dev environment's Gaia, `http://gaia-dev.default.svc.cluster.local`). It gets an
  OAuth2 client-credentials token from `<gaiaUrl>/api/v1/token` as an `observability` service client, and sends it only
  to that host. The client id and secret come from the `grafana-gaia-watchdog` secret, never from values.
- **Queries.** Each rule and panel asks for one kind with `?limit=1&query=((Runtimeoverdue.kind : <kind>))` and reads
  `meta.count` (the rows on that page, so 0 or 1: "any overdue", not how many) with Infinity's backend parser (the one
  alerting runs). A healthy kind gives 0, not an empty result,
  so **No data** and **Error** only happen when Gaia cannot be read: Gaia down or unreachable, the client disabled
  or its secret wrong. Both are Alerting, on every watchdog rule.
- **Rules** (group Runtime clock): *Clock stalled* (critical) on any `clock.tick` row, with a 2-minute pending
  period so a Hermes rollout does not page; *Expectations overdue: kind* (warning) for each other kind. The `kind`
  label names it.

### Queue watchdog

The lane rules read Gaia's read-only `runtimelane` resource (one row per lane: `lagSeconds`, `readyJobs`, `leasedJobs`,
`deadRecentJobs`, `deadJobs`) through the same Gaia datasource and `observability` client as the clock watchdog. Each rule asks
for one lane (`?limit=1&query=((Runtimelane.id : <lane>))`), and a lane's row always exists, so No data and Error mean Gaia
could not be read and are Alerting. Rules *Queue lag: lane* and *Dead jobs: lane* are in the group Runtime queues; the lane
label names the lane. The dashboard tables show every lane (`limit=50`). Out of scope here: a circuit-open alert (Reliability phase).

The lane list is `alerting.queueLag.targets`: a lane added to `runtime.lanes` needs its target there. *Dead jobs* reads the
15-minute window `deadRecentJobs`, so it fires once and resolves after 15 minutes even if the dead jobs are still unhandled
(`deadJobs` stays above 0 on the dashboard); a second death inside the window does not notify again.

To check it, stop the workers of a lane with a ready job (*Queue lag* fires after its target plus 5 minutes), or make a job
of a lane die (*Dead jobs* fires within a minute).

**Creating the client.** Service clients are created by enrollment (Gaia RBAC D-066, D-070), so no secret is typed
by hand into Gaia. Against the Gaia that `gaiaUrl` names (its public URL below):

```sh
# 1. Request a client of kind observability. Keep id and pollToken; userCode is what the admin approves.
curl -s -X POST https://<gaia>/api/v1/serviceenrollment -H 'Content-Type: application/json' \
  -d '{"data":{"type":"serviceenrollment","attributes":{"name":"grafana-watchdog","kind":"observability"}}}'
# 2. An admin approves the request with that userCode (PATCH its status to approved), or step 1 carries an
#    enrollmentToken issued by an admin (POST /api/v1/serviceenrollmenttoken, kind observability).
# 3. Poll once approved: the answer carries clientId and clientSecret, this once.
curl -s 'https://<gaia>/api/v1/serviceenrollment/<id>?pollToken=<pollToken>'
# 4. Store them for Grafana and restart it.
kubectl -n observability create secret generic grafana-gaia-watchdog \
  --from-literal=GAIA_WATCHDOG_CLIENT_ID='<clientId>' --from-literal=GAIA_WATCHDOG_CLIENT_SECRET='<clientSecret>'
kubectl -n observability rollout restart deployment/grafana
```

Without the secret Grafana still starts, but every watchdog rule fails to read Gaia and alarms. To revoke the
watchdog, disable the service client in Gaia; its tokens are deleted and the rules go to Error, so Alerting.

**Checking it.** The Platform health dashboard shows 0 for each kind and the clock as Ticking. Then:

- stop Hermes: *Clock stalled* fires within about 2 minutes of the clock's last tick going stale (3 intervals);
- pause every worker while a schedule is due: *Expectations overdue: schedule.fire* fires;
- stop Gaia, or disable the client: every watchdog rule goes to No data or Error, which is Alerting.

**Trying it locally.** `p4m obs` (the local `grafana/otel-lgtm` stack) has no Infinity plugin or Gaia datasource.
For a local check, run a throwaway `grafana/grafana:12.3.1` on the p4m docker network with
`GF_PLUGINS_PREINSTALL_SYNC=yesoreyeram-infinity-datasource@4.1.9`, the `GAIA_WATCHDOG_*` variables set to an
observability client of a local Gaia, and this chart's Gaia datasource, Runtime clock rules and Platform health
dashboard as provisioning files (from `helm template`, with the datasource URL set to the Gaia container,
e.g. `http://gaia-dev`). A Gaia test slot has such a client seeded (api-tester profile `serviceObservability`).

## Postgres exporter

Postgres has no metrics of its own (doc *Process Platform — Observability*, section 4.1), so each environment database
gets an exporter: `postgres-exporter-dev` and `postgres-exporter-qa`, two aliases of the upstream chart. Both are off
in `values.yaml`; `values-<env>.yaml` turns each on with its Postgres `host` and `database` (the values of that
environment's Gaia `DB_HOST` and `DB_NAME`). Everything else is shared, in the `postgres-exporter-dev` block of
`values.yaml` (the qa block is a YAML merge of it).

The rendering fails when an exporter is enabled without its `host` or `database`. The shared `sslmode` is `disable`,
which is fine for a Postgres in the cluster or on the private network; for a Postgres reached over a public network,
set `config.datasource.sslmode: require` (or `verify-full`) for that environment, or the role's password crosses the
network in clear.

- **Scraping.** The metrics store scrapes every exporter Service in the release namespace every 30 s (job
  `postgres-exporter`, `metrics-store.scrapeConfigs.postgres-exporter`) and labels its series
  `deployment_environment_name` from the Service name, the label the OTLP series carry. A disabled exporter has no
  Service and so no target.
- **Metrics.** The exporter's default collectors (connections, `pg_stat_activity`, locks, `pg_stat_database`,
  `pg_stat_user_tables`, settings, database sizes) plus the custom queries in `postgres/queries.yaml`, loaded with
  `--extend.query-path` from the `postgres-exporter-queries` ConfigMap: `p4m_table_total_bytes` and
  `p4m_table_row_estimate` (label `table_name`) for `jobs`, `job_attempts`, `outbox`, `workflow_runs`,
  `workflow_run_steps`, `integration_deliveries` and `integration_inbox`, the tables retention keeps small. They read
  the catalog only. The exporter reads the file when it starts: after changing it, restart the exporters (below).
- **pg_stat_statements.** Its collector is off, because it fails every scrape where the extension is missing. Where
  the extension is installed (`shared_preload_libraries` and `CREATE EXTENSION pg_stat_statements` in the database),
  turn it on for that environment in `values-<env>.yaml`, keeping the query path:

  ```yaml
  postgres-exporter-dev:
    config:
      extraArgs:
        - --extend.query-path=/etc/postgres-exporter/queries.yaml
        - --collector.stat_statements
  ```

- **Dashboard.** *Postgres* (`dashboards/postgres.json`, uid `p4m-postgres`), filtered by environment: exporter up,
  connections in use against `max_connections`, connections by state, sessions waiting on a lock and how long,
  deadlocks, the longest running transactions, the slowest statements (empty without pg_stat_statements), the runtime
  tables' sizes and row estimates, database sizes and the largest tables. If two environments share one Postgres
  server, each exporter reports the whole server's connections and databases: read them by `datname`.
- **No alerts** on these metrics yet.

**The role.** Each exporter logs in as `p4m_exporter`, a read-only role with `pg_monitor`. It is not a migration:
create it once per Postgres server, as a superuser, with the password from the `POSTGRES_EXPORTER_PASSWORD`
repository secret (`\password` asks for it, so it stays out of the shell history and the server log):

```sql
CREATE ROLE p4m_exporter WITH LOGIN CONNECTION LIMIT 3;
GRANT pg_monitor TO p4m_exporter;
ALTER ROLE p4m_exporter SET default_transaction_read_only = on;
\password p4m_exporter
```

`pg_monitor` reads the statistics views and settings and sizes any table, but no table's rows. The role needs
`CONNECT` on the environment's database (every role has it unless `PUBLIC`'s was revoked: then
`GRANT CONNECT ON DATABASE <db> TO p4m_exporter;`), and the server's `pg_hba.conf` must accept it from the cluster.

**The secret.** The password reaches the exporters through the `postgres-exporter` secret (key `password`), never
values. Every deploy creates or updates it from the `POSTGRES_EXPORTER_PASSWORD` repository secret, on standard input,
with `sync-postgres-exporter-secret.sh` (as Grafana's admin password, [Secrets](#secrets)). By hand, on the server,
from the chart directory (type the password and Enter):

```sh
KUBECONFIG=<kubeconfig> sh sync-postgres-exporter-secret.sh
```

The exporters read the password and the custom queries only when they start. After changing either, restart them:

```sh
kubectl -n observability rollout restart deployment/postgres-exporter-dev deployment/postgres-exporter-qa
```

**Checking it.** The *Postgres* dashboard's *Exporter up* shows 1 per environment. 0 means the exporter runs but
cannot log in or reach the database: its log (`kubectl -n observability logs deployment/postgres-exporter-dev`) says
which. A pod stuck in `CreateContainerConfigError` is missing the `postgres-exporter` secret.

## Secrets

These live in the release namespace on the server and are never committed.

| Secret | Keys | Required |
|---|---|---|
| `grafana-admin` | `admin-user`, `admin-password` | yes: Grafana does not start without it. The deploy workflow creates it from the `GRAFANA_ADMIN_PASSWORD` repository secret |
| `grafana-gaia-watchdog` | `GAIA_WATCHDOG_CLIENT_ID`, `GAIA_WATCHDOG_CLIENT_SECRET` | no for Grafana to start; without it the watchdog rules alarm. See [Clock watchdog](#clock-watchdog) |
| `postgres-exporter` | `password` | yes where an exporter is on: its pod does not start without it. The deploy workflow creates it from the `POSTGRES_EXPORTER_PASSWORD` repository secret. See [Postgres exporter](#postgres-exporter) |
| `grafana-smtp` | `GF_SMTP_ENABLED` (`true`), `GF_SMTP_HOST` (`host:port`), `GF_SMTP_USER`, `GF_SMTP_PASSWORD`, `GF_SMTP_FROM_ADDRESS`, optionally `GF_SMTP_FROM_NAME` | no: without it email is off |

**Admin password.** The repository secret `GRAFANA_ADMIN_PASSWORD` is the source of truth: one line, at least 12
characters (Grafana refuses short passwords). Every deploy sends it to the server on standard input, never on a
command line:

- before the helm upgrade, `sync-admin-secret.sh` creates the namespace if needed and creates or updates
  `grafana-admin` (`admin-user` is always `admin`);
- after it, `reset-admin-password.sh` waits for Grafana and sets the live password with
  `grafana cli admin reset-admin-password`. Grafana reads the secret only when it first creates its database, so
  without this a changed password would never reach the login. The reset targets Grafana's first user (id 1), the
  one created from `admin-user`.

A password changed in Grafana's UI is therefore reset on the next deploy; change the repository secret instead. If
the reset fails (Grafana not ready, password refused), the deploy fails and says so: the secret then holds the new
password and the login the old one until a deploy succeeds. To run either script by hand on the server, from the
chart directory (type the password and Enter):

```sh
KUBECONFIG=<kubeconfig> sh sync-admin-secret.sh
KUBECONFIG=<kubeconfig> sh reset-admin-password.sh
```

**SMTP**, created by hand:

```sh
kubectl create namespace observability     # if it does not exist yet
kubectl -n observability create secret generic grafana-smtp \
  --from-literal=GF_SMTP_ENABLED=true --from-literal=GF_SMTP_HOST='<host>:587' \
  --from-literal=GF_SMTP_USER='<user>' --from-literal=GF_SMTP_PASSWORD='<password>' \
  --from-literal=GF_SMTP_FROM_ADDRESS='grafana@projects4.me'
```

After changing the SMTP secret, restart Grafana: `kubectl -n observability rollout restart deployment/grafana`.

## Install and upgrade

The upstream repositories must be known to Helm once per machine:

```sh
helm repo add prometheus-community https://prometheus-community.github.io/helm-charts
helm repo add grafana https://grafana.github.io/helm-charts
helm repo add open-telemetry https://open-telemetry.github.io/opentelemetry-helm-charts
```

Then, from the gaia repo root:

```sh
helm dependency build observability/          # fetches the versions in Chart.lock into observability/charts/
helm upgrade --install observability observability/ \
  -n observability --create-namespace -f observability/values-ovh.yaml
```

The same command upgrades. To bump an upstream chart, change its version in `Chart.yaml`, run
`helm dependency update observability/` and commit `Chart.lock` (`charts/` is not committed).

Check a change before applying it:

```sh
helm template observability observability/ -f observability/values-ovh.yaml --set global.routing.mode=host
helm template observability observability/ -f observability/values-ovh.yaml --set global.routing.mode=path
```

## Routing

Grafana is reached either on its own subdomain or as a path under a shared domain. Both are set in
`global.routing` (it is under `global` so the Grafana subchart builds its URLs from the same values). The logic
lives in `templates/_routing.tpl`, which any service this chart exposes later reuses.

| Value | Default | Meaning |
|---|---|---|
| `global.routing.mode` | `host` | `host` or `path` |
| `global.routing.host` | `""` | host mode: Grafana's host, e.g. `grafana.projects4.me` |
| `global.routing.domain` | `""` | path mode: the shared domain, e.g. `projects4.me` |
| `global.routing.pathPrefix` | `/grafana` | path mode: Grafana's prefix on the domain |
| `global.routing.ingressClassName` | `traefik` | ingress class, always set |
| `global.routing.tls.enabled` | `false` (`true` in `values-ovh.yaml`) | TLS through cert-manager |
| `global.routing.tls.issuer` | `letsencrypt` | cert-manager ClusterIssuer |

- **Host mode**: an ingress for `host` at `/`. Grafana's `root_url` is `https://<host>/`.
- **Path mode**: an ingress for `domain` at `pathPrefix`. Grafana's `root_url` is `https://<domain><prefix>/` and
  `serve_from_sub_path` is `true`, so login redirects, links, assets and alert-email links keep the prefix. The
  prefix is not stripped by the ingress: Grafana serves it itself.

Rendering fails with a clear message when the mode is unknown, or the host (host mode) or domain (path mode) is
missing. With TLS on, the ingress requests a certificate for the host or domain into the secret
`<release>-grafana-tls` (`observability-grafana-tls` with the release name above).

## Retention and sizes

| Setting | Value | Where |
|---|---|---|
| Metrics store retention | 30 days | `metrics-store.server.retention` |
| Metrics store disk cap (optional) | none | `metrics-store.server.retentionSize`, e.g. `18GB` |
| Metrics store volume | 20 Gi | `metrics-store.server.persistentVolume.size` |
| Loki retention | 14 days (`336h`) | `loki.loki.limits_config.retention_period` |
| Loki volume | 20 Gi | `loki.singleBinary.persistence.size` |
| Grafana volume | 5 Gi | `grafana.persistence.size` |
| Tempo retention | 7 days (`168h`) | `tempo.tempo.retention` |
| Tempo volume | 10 Gi | `tempo.persistence.size` |

Loki makes stream labels from a fixed set of resource attributes the collector sends: `service_name`,
`service_namespace`, `deployment_environment_name`, `k8s_namespace_name`, `k8s_pod_name`, `k8s_container_name` and
the workload names (`k8s_deployment_name`, …). Everything else lands in structured metadata. Keep high-cardinality
values (ids, users, requests) out of resource attributes.

## Resources

| Container | Requests | Limits |
|---|---|---|
| Metrics store | 250m CPU, 768 Mi | 1 CPU, 1536 Mi |
| Metrics store config reloader | 10m, 32 Mi | 50m, 64 Mi |
| Loki | 200m, 512 Mi | 1 CPU, 1 Gi |
| Loki rules sidecar | 10m, 64 Mi | 50m, 256 Mi |
| Grafana | 100m, 256 Mi | 500m, 512 Mi |
| Grafana init (volume chown) | 10m, 16 Mi | 50m, 32 Mi |
| OpenTelemetry Collector (per node) | 100m, 256 Mi | 500m, 512 Mi |
| Tempo | 100m, 256 Mi | 1 CPU, 1 Gi |
| Postgres exporter (each, when on) | 10m, 32 Mi | 100m, 128 Mi |
| **Total** (both exporters on) | **~800m CPU, ~2.3 Gi** | **~4.4 CPU, ~5.1 Gi** |

Requests (~2.3 Gi) stay within the doc's 3–4 GB estimate. The limits add up to more (~5.1 Gi with both exporters and
Tempo), but they are ceilings and are not expected to be reached together. The Loki
memcached caches, canary and gateway are off.

The rules sidecar shares the `loki-0` pod, so the pod is Ready only while both containers are. If the sidecar
crash-loops (at a 64 Mi limit k8s-sidecar 2.x is OOM-killed on start), Loki leaves the `loki` Service's endpoints
and every Loki query from Grafana fails with `plugin.requestFailureError`, even though the `loki` container is
healthy. Check `kubectl -n observability get pod loki-0` shows `2/2` after changing its resources.

## Deploy workflow

`.github/workflows/cd-observability.yml` deploys the release to OVH. It runs on a push to `dev` that changes
`observability/**` (or the workflow itself) and by hand (`workflow_dispatch`). It does not run per environment: the
release is shared, and a `concurrency` group keeps two workflow runs from overlapping (it does not stop a `helm`
command run by hand on the server at the same time). The workflow checks its secrets, copies the chart to the server
over SSH, syncs Grafana's admin secret, runs the chart's `deploy.sh` there and sets Grafana's admin password. In
order:

1. the workflow fails, naming them, when any required repository secret below is empty;
2. it copies the chart to the server;
3. it sends `GRAFANA_ADMIN_PASSWORD` on standard input to `sync-admin-secret.sh` (Secrets above), which creates the
   namespace if needed and creates or updates `grafana-admin`, then `POSTGRES_EXPORTER_PASSWORD` to
   `sync-postgres-exporter-secret.sh`, which does the same for `postgres-exporter`;
4. `deploy.sh` fails when the `grafana-admin` secret is missing in the `observability` namespace (Grafana would never
   start, and helm would only wait out its timeout): a safety net behind step 3, and the stop for a hand run that
   skipped it;
5. it fails when the release is stuck (`pending-*` or `uninstalling`) from an interrupted run (see Recover a stuck
   release). A cluster it cannot reach fails the deploy here too;
6. it registers the https repositories of the chart's dependencies (`helm dependency list`) that the server does not
   know yet. A URL already registered, under any name, is left alone (`helm dependency build` finds repositories by
   URL). A new one is named after the URL's first host label (`grafana`, `open-telemetry`, `prometheus-community`);
   if that name is already used for another URL, the deploy fails rather than repointing it for everything else on
   the server. To resolve it, register that URL once by hand under a free name (`helm repo add <name> <url>`);
7. it runs `helm dependency build` (which refreshes the repository indexes), then `helm upgrade --install observability
   . -n observability -f values-ovh.yaml --atomic --timeout 10m`;
8. it sends the password again, to `reset-admin-password.sh`, which waits for Grafana and sets the live login.

`deploy.sh` can also be run by hand from the chart directory on the server: `KUBECONFIG=<kubeconfig> sh deploy.sh`.

With `--atomic`, a failed upgrade is rolled back with the same timeout, so helm can take twice `HELM_TIMEOUT` (10m,
set in the workflow's Deploy step; `deploy.sh` defaults to 10m). The Deploy step's `command_timeout` (30m) must stay
above that: a cut SSH session stops helm before it can finish or roll back, and can leave the release stuck.

Server prerequisites: `helm`, and `kubectl` or `k3s`, on the PATH of the deploy user's non-interactive shell (an
interactive alias does not count; check with `ssh <user>@<host> 'type -P helm'`); the kubeconfig at `KUBECONFIG_PATH`
readable by that user; the chart directory; and the secrets in the Secrets section.

Secrets (repository secrets, shared with Gaia's `cd-ovh.yml`):

| Secret | Use | New |
|---|---|---|
| `OVH_HOST`, `OVH_USERNAME`, `OVH_KEY` | SSH access to the server | no |
| `OVH_PORT` | SSH port; optional, 22 when empty | no |
| `KUBECONFIG_PATH` | kubeconfig on the server, used by `helm` and `kubectl` | no |
| `OVH_OBSERVABILITY_HELM_PATH` | directory on the server the chart is copied into, e.g. `/home/<user>/observability` | **yes** |
| `GRAFANA_ADMIN_PASSWORD` | Grafana's admin password (Secrets above) | **yes** |
| `OVH_KNOWN_HOSTS` | the server's SSH host key, in `known_hosts` format | **yes** |
| `POSTGRES_EXPORTER_PASSWORD` | the `p4m_exporter` role's password ([Postgres exporter](#postgres-exporter)); one line, at least 12 characters | **yes** |

Steps 3 and 8 use plain `ssh` (`.github/scripts/observability-ssh.sh`), not ssh-action, so that the password travels
on standard input, and they pin the host key from `OVH_KNOWN_HOSTS`: the password is never sent to a server that only
claims to be ours. To fill it, on a machine you trust run `ssh-keyscan -p <port> <OVH_HOST>` (with the same host
value as the secret; with port 22 drop `-p`), check that its fingerprints (`ssh-keygen -lf -` on that output) match
`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` run on the server, and paste the lines as the secret.

Use a directory dedicated to this chart: files are copied over it and not deleted, so a file removed from the repo
stays on the server until removed by hand.

### Roll back

```sh
helm --kubeconfig <kubeconfig> -n observability history observability     # find the last good revision
helm --kubeconfig <kubeconfig> -n observability rollback observability [REVISION]
```

Without a revision, `helm rollback observability` returns to the previous one. A rollback does not revert the
repository: revert the commit on `dev` as well, or the next push deploys the change again.

### Recover a stuck release

A deploy interrupted mid-way can leave the release `pending-install`, `pending-upgrade`, `pending-rollback` or
`uninstalling`, and helm then refuses every later upgrade. The workflow stops with the state; check it and recover by hand:

```sh
helm --kubeconfig <kubeconfig> -n observability status observability
helm --kubeconfig <kubeconfig> -n observability uninstall observability    # pending-install or uninstalling
helm --kubeconfig <kubeconfig> -n observability rollback observability     # pending-upgrade or pending-rollback
```

After an uninstall, check `kubectl -n observability get all,pvc`. Volume claims made by a StatefulSet (Loki's) are
not removed with the release and are reused by the next install; delete them by hand only to start from empty data.
