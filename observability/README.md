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

The metrics store has the OTLP receiver on (`--web.enable-otlp-receiver`), so the OpenTelemetry Collector pushes
metrics to `http://metrics-store/api/v1/otlp/v1/metrics`. Its bundled node-exporter, kube-state-metrics,
alertmanager and pushgateway are off (Grafana does the alerting), and it scrapes only itself.

Grafana gets two provisioned datasources, **Metrics store** (default) and **Loki**, and anonymous access is off.

Dashboards and alert rules are kept as code, see [Dashboards and alerting](#dashboards-and-alerting). Not in this chart yet: Tempo.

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
| logs | OTLP, pod logs | memory_limiter, k8s_attributes, transform/environment, redaction, batch | Loki, `http://loki:3100/otlp` |
| metrics | OTLP, kubelet | memory_limiter, k8s_attributes, transform/environment, redaction, batch | metrics store, `http://metrics-store/api/v1/otlp/v1/metrics` |
| traces | OTLP | memory_limiter, k8s_attributes, transform/environment, redaction, batch | debug (sampled to the collector's log) |

- **Environment.** `transform/environment` sets the resource attribute `deployment.environment.name` from the
  namespace suffix: `gaia-dev` → `dev`, `hermes-qa` → `qa` (also `staging`, `prod`). A value the sender sets wins.
  Namespaces without such a suffix (`observability`, `kube-system`) get none. It is `deployment.environment.name`
  (the current semantic convention), the attribute the metrics store already promotes to a label.
- **Redaction backstop** (doc section 4.2). The `redaction` processor masks with `****` the value of every log,
  metric, span and resource attribute whose key ends in `key`, `password`, `passwd`, `pwd`, `secret`, `token`,
  `passphrase`, `credential(s)`, `authorization` or `cookie`, in any case and with or without a separator:
  `password`, `db.password`, `API_KEY`, `apiKey`, `client_secret`, `clientSecret`, `access_token`. Plural keys such
  as `gen_ai.usage.input_tokens` are counts and are kept; keys like `cache.key` are masked too. It does not look inside log bodies. Services stay
  responsible for redacting first; this only catches what slips through.
- **Traces.** Accepted, so senders get no errors, but not stored until Tempo (phase 2): the debug exporter logs a
  one-line summary per batch, the first 5 each second and then 1 in 200.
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
`deployment_environment_name` = `dev`; `{k8s_namespace_name="gaia-dev"}` shows the Gaia pods' logs;
`container_cpu_time_seconds_total` or `k8s_pod_memory_working_set_bytes` on the metrics store shows the kubelet
metrics.

## Dashboards and alerting

Both are code in this chart and load without a manual import (decision PP-007). Grafana's sidecars watch the release
namespace for ConfigMaps this chart builds; everything provisioned this way is read-only in the Grafana UI.

| What | Source | ConfigMap template |
|---|---|---|
| Dashboards (JSON, label `grafana_dashboard`) | `dashboards/*.json` | `templates/dashboards-configmap.yaml`, one ConfigMap per file |
| Alert rules, contact point, notification policy (label `grafana_alert`) | `alerting/*.yaml`, rendered with `tpl` | `templates/alerting-configmap.yaml` |

Add a dashboard by dropping its JSON (with a fixed `uid`) into `dashboards/`; add a rule to `alerting/rules.yaml`.

**Dashboards**

- **Containers**: CPU, memory working set, memory against limit (%), restarts in the last 15 minutes and network in
  and out, per namespace and pod (variables `namespace`, `pod`). From the kubelet metrics, plus
  `k8s_container_restarts` and `k8s_container_memory_limit_bytes` from the collector's `clusterMetrics` preset.
- **Logs**: log volume and error-level rate (`detected_level` error, critical or fatal) per service and
  environment, and a log panel; variables `environment`, `service` and a free-text `Contains` filter.

**Alert rules** (group Containers and group Telemetry, evaluated every minute; thresholds under `alerting` in
`values.yaml`). All have No data and Error state set to Alerting.

| Rule | Fires when | Values |
|---|---|---|
| Pod restarting | a container restarted more than 3 times in 15 minutes | `alerting.podRestarts.count`, `.window` |
| Container memory near its limit | working set above 90 % of the limit for 5 minutes | `alerting.memoryNearLimit.percent`, `.for` |
| Persistent volume nearly full | a PVC more than 80 % full for 5 minutes | `alerting.volumeFull.percent`, `.for` |
| No data from the collector | no kubelet metric samples for 2 minutes (the query returns nothing, which is Alerting) | `alerting.collectorSilence.window` |

**Contact point.** One email contact point, `Ops email`, is the default of the notification policy. Set the
recipients in `alerting.email.addresses` (comma-separated; rendering fails without it). Sending uses the SMTP settings
of the `grafana-smtp` secret. Links in the emails are built from Grafana's `root_url`, so they work in host and path
routing.

**Path routing.** The alerts sidecar reloads provisioning through Grafana's local API, which in path mode lives under
the prefix. Set `grafana.sidecar.alerts.reloadURL` to `http://localhost:3000/<pathPrefix>/api/admin/provisioning/alerting/reload`
(e.g. `/grafana/`) when `global.routing.mode` is `path`. Dashboards need no reload: Grafana re-reads them from disk.

**Checking after a deploy.** Dashboards *Containers* and *Logs* appear under Dashboards and show data; Alerting →
Alert rules lists the four rules as provisioned. To test the silence alert, scale the collector down
(`kubectl -n observability rollout pause` is not enough; use
`kubectl -n observability patch daemonset observability-otel-collector -p '{"spec":{"template":{"spec":{"nodeSelector":{"none":"true"}}}}}'`,
and remove the patch afterwards): the *No data from the collector* alert fires within about 3 minutes.

## Secrets

Create these in the release namespace on the server before installing. They are never committed.

| Secret | Keys | Required |
|---|---|---|
| `grafana-admin` | `admin-user`, `admin-password` | yes: Grafana does not start without it |
| `grafana-smtp` | `GF_SMTP_ENABLED` (`true`), `GF_SMTP_HOST` (`host:port`), `GF_SMTP_USER`, `GF_SMTP_PASSWORD`, `GF_SMTP_FROM_ADDRESS`, optionally `GF_SMTP_FROM_NAME` | no: without it email is off |

```sh
kubectl create namespace observability
kubectl -n observability create secret generic grafana-admin \
  --from-literal=admin-user=admin --from-literal=admin-password='<password>'
kubectl -n observability create secret generic grafana-smtp \
  --from-literal=GF_SMTP_ENABLED=true --from-literal=GF_SMTP_HOST='<host>:587' \
  --from-literal=GF_SMTP_USER='<user>' --from-literal=GF_SMTP_PASSWORD='<password>' \
  --from-literal=GF_SMTP_FROM_ADDRESS='grafana@projects4.me'
```

After changing a secret, restart Grafana: `kubectl -n observability rollout restart deployment/grafana`.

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
| Grafana | 100m, 256 Mi | 500m, 512 Mi |
| Grafana init (volume chown) | 10m, 16 Mi | 50m, 32 Mi |
| OpenTelemetry Collector (per node) | 100m, 256 Mi | 500m, 512 Mi |
| **Total** | **~670m CPU, ~1.8 Gi** | **~3.1 CPU, ~3.6 Gi** |

This stays within the doc's 3–4 GB estimate. The Loki memcached caches, canary, gateway and rules sidecar are off.

## Deploy workflow

`.github/workflows/cd-observability.yml` deploys the release to OVH. It runs on a push to `dev` that changes
`observability/**` (or the workflow itself) and by hand (`workflow_dispatch`). It does not run per environment: the
release is shared, and a `concurrency` group keeps two deploys from overlapping. It copies the chart to the server
over SSH, runs `helm dependency build`, then `helm upgrade --install observability . -n observability
--create-namespace -f values-ovh.yaml`. The upstream Helm repositories and the secrets above must already exist on
the server.

Secrets (repository secrets, shared with Gaia's `cd-ovh.yml`):

| Secret | Use | New |
|---|---|---|
| `OVH_HOST`, `OVH_PORT`, `OVH_USERNAME`, `OVH_KEY` | SSH access to the server | no |
| `KUBECONFIG_PATH` | kubeconfig on the server, passed to `helm --kubeconfig` | no |
| `OVH_OBSERVABILITY_HELM_PATH` | directory on the server the chart is copied into, e.g. `/home/<user>/observability` | **yes** |

Use a directory dedicated to this chart: files are copied over it and not deleted, so a file removed from the repo
stays on the server until removed by hand.

### Roll back

```sh
helm --kubeconfig <kubeconfig> -n observability history observability     # find the last good revision
helm --kubeconfig <kubeconfig> -n observability rollback observability [REVISION]
```

Without a revision, `helm rollback observability` returns to the previous one. A rollback does not revert the
repository: revert the commit on `dev` as well, or the next push deploys the change again.
