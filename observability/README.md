# Observability chart

The self-hosted observability stack for Projects4Me (decision PP-007, Gaia doc *Process Platform — Observability*).
It is one Helm release, `observability`, in its own namespace, shared by the dev and qa environments. It is kept
apart from `helm/`, which is Gaia's own chart.

| Component | Upstream chart (pinned in `Chart.yaml`) | In-cluster address | Exposed |
|---|---|---|---|
| Metrics store | `prometheus-community/prometheus` 31.2.0 (alias `metrics-store`) | `http://metrics-store` | no |
| Loki (single binary, filesystem) | `grafana/loki` 7.7.0 | `http://loki:3100` | no |
| Grafana | `grafana/grafana` 10.5.15 | `http://grafana` | yes, see [Routing](#routing) |

The metrics store has the OTLP receiver on (`--web.enable-otlp-receiver`), so the OpenTelemetry Collector pushes
metrics to `http://metrics-store/api/v1/otlp/v1/metrics`. Its bundled node-exporter, kube-state-metrics,
alertmanager and pushgateway are off (Grafana does the alerting), and it scrapes only itself.

Grafana gets two provisioned datasources, **Metrics store** (default) and **Loki**, and anonymous access is off.

Not in this chart yet: the OpenTelemetry Collector, dashboards, alert rules and Tempo.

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

Loki's log streams carry these labels, set by the collector: `service`, `namespace`, `environment`, `workspace`,
`lane`. Keep labels to that low-cardinality set.

## Resources

| Container | Requests | Limits |
|---|---|---|
| Metrics store | 250m CPU, 768 Mi | 1 CPU, 1536 Mi |
| Metrics store config reloader | 10m, 32 Mi | 50m, 64 Mi |
| Loki | 200m, 512 Mi | 1 CPU, 1 Gi |
| Grafana | 100m, 256 Mi | 500m, 512 Mi |
| Grafana init (volume chown) | 10m, 16 Mi | 50m, 32 Mi |
| **Total** | **~570m CPU, ~1.6 Gi** | **~2.6 CPU, ~3.1 Gi** |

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
