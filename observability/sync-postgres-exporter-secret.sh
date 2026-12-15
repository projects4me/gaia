#!/bin/sh
# Creates or updates the postgres-exporter secret (and the namespace) from the password on standard input: the
# password of the read-only role the Postgres exporters log in as (README: Postgres exporter). The exporters read it
# only when they start: after changing it, restart them (README: Postgres exporter).
#
# Run on the server by .github/workflows/cd-observability.yml before deploy.sh, or by hand:
#   cd <chart directory> && KUBECONFIG=<kubeconfig> sh sync-postgres-exporter-secret.sh   (then type the password and Enter)
#
# @license AGPLv3

set -eu
: "${KUBECONFIG:?set KUBECONFIG to the path of the cluster kubeconfig}"
. "$(dirname "$0")/lib.sh"

ensure_namespace() {
  out=$($KUBECTL get namespace "$NAMESPACE" --ignore-not-found -o name)
  [ -n "$out" ] || $KUBECTL create namespace "$NAMESPACE"
}

# Server-side apply, as in sync-admin-secret.sh: idempotent, and the value is not copied into an annotation.
apply_secret() {
  printf '%s' "$PASSWORD" |
    $KUBECTL -n "$NAMESPACE" create secret generic "$EXPORTER_SECRET" \
      --from-file="$EXPORTER_SECRET_KEY"=/dev/stdin \
      --dry-run=client -o yaml |
    $KUBECTL apply --server-side --force-conflicts --field-manager=observability-deploy -f -
}

pick_kubectl
read_password "The Postgres exporter password" POSTGRES_EXPORTER_PASSWORD
ensure_namespace
apply_secret
