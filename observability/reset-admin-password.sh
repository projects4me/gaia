#!/bin/sh
# Sets the live Grafana admin password (user id 1, see ADMIN_USER in lib.sh) from standard input, after waiting for
# Grafana's rollout. Grafana reads the grafana-admin secret only when it first creates its database, so without this
# a changed password would stay in the secret and never reach the login.
#
# Run on the server by .github/workflows/cd-observability.yml after deploy.sh, or by hand:
#   cd <chart directory> && KUBECONFIG=<kubeconfig> sh reset-admin-password.sh   (then type the password and Enter)
#
# @license AGPLv3

set -eu
: "${KUBECONFIG:?set KUBECONFIG to the path of the cluster kubeconfig}"
. "$(dirname "$0")/lib.sh"

ROLLOUT_TIMEOUT=5m

wait_for_grafana() {
  $KUBECTL -n "$NAMESPACE" rollout status "deployment/$GRAFANA_DEPLOYMENT" --timeout="$ROLLOUT_TIMEOUT" >/dev/null ||
    fail "Grafana did not become ready within $ROLLOUT_TIMEOUT; its admin password was not set." \
      "The $ADMIN_SECRET secret may now differ from the login: run the workflow again once Grafana is up."
}

reset_password() {
  if ! printf '%s\n' "$PASSWORD" |
    $KUBECTL -n "$NAMESPACE" exec -i "deployment/$GRAFANA_DEPLOYMENT" -c "$GRAFANA_CONTAINER" -- \
      grafana cli admin reset-admin-password --password-from-stdin >/dev/null; then
    fail "Grafana refused the new admin password (output above); the login is unchanged." \
      "The $ADMIN_SECRET secret may now differ from the login: fix GRAFANA_ADMIN_PASSWORD and run the workflow again."
  fi
  echo "Grafana admin password set."
}

pick_kubectl
read_password
wait_for_grafana
reset_password
