#!/bin/sh
# Creates or updates the grafana-admin secret (and the namespace) from the password on standard input, so Grafana has
# it before helm installs or upgrades. Grafana reads the secret only when it first creates its database:
# reset-admin-password.sh, run after the deploy, makes a changed password take effect.
#
# Run on the server by .github/workflows/cd-observability.yml before deploy.sh, or by hand:
#   cd <chart directory> && KUBECONFIG=<kubeconfig> sh sync-admin-secret.sh   (then type the password and Enter)
#
# @license AGPLv3

set -eu
: "${KUBECONFIG:?set KUBECONFIG to the path of the cluster kubeconfig}"
. "$(dirname "$0")/lib.sh"

ensure_namespace() {
  out=$($KUBECTL get namespace "$NAMESPACE" --ignore-not-found -o name)
  [ -n "$out" ] || $KUBECTL create namespace "$NAMESPACE"
}

# Server-side apply: idempotent, takes over a secret made by hand with kubectl create, and unlike client-side apply
# does not copy the data into an annotation. admin-user is always set to ADMIN_USER (lib.sh).
apply_secret() {
  printf '%s' "$PASSWORD" |
    $KUBECTL -n "$NAMESPACE" create secret generic "$ADMIN_SECRET" \
      --from-literal=admin-user="$ADMIN_USER" --from-file=admin-password=/dev/stdin \
      --dry-run=client -o yaml |
    $KUBECTL apply --server-side --force-conflicts --field-manager=observability-deploy -f -
}

pick_kubectl
read_password
ensure_namespace
apply_secret
