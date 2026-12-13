#!/bin/sh
# Installs or upgrades the observability release from this chart directory.
#
# Run on the server by .github/workflows/cd-observability.yml after the chart is copied, or by hand:
#   cd <chart directory> && KUBECONFIG=<kubeconfig> sh deploy.sh
# Each check stops the deploy with the reason and how to fix it (README: Deploy workflow).
#
# @license AGPLv3

set -eu
: "${KUBECONFIG:?set KUBECONFIG to the path of the cluster kubeconfig}"
. "$(dirname "$0")/lib.sh"

RELEASE=observability
# How long helm waits. --atomic's rollback after a failure waits as long again, so whatever runs this script must
# allow more than twice this. The workflow sets it next to its command_timeout.
HELM_TIMEOUT=${HELM_TIMEOUT:-10m}

# Grafana does not start without its admin secret; helm would only wait out its timeout.
check_admin_secret() {
  # --ignore-not-found: a missing secret (or namespace) prints nothing, so a non-zero exit is always a cluster error.
  if ! out=$($KUBECTL -n "$NAMESPACE" get secret "$ADMIN_SECRET" --ignore-not-found -o name 2>&1); then
    fail "Cannot query the cluster for the $ADMIN_SECRET secret (KUBECONFIG=$KUBECONFIG):" "$out"
  fi
  if [ -z "$out" ]; then
    fail "The $ADMIN_SECRET secret is missing in the $NAMESPACE namespace." \
      "The workflow creates it from the GRAFANA_ADMIN_PASSWORD repository secret; by hand: sh sync-admin-secret.sh" \
      "(README: Secrets), then deploy again."
  fi
}

# A release left pending or uninstalling by an interrupted run blocks every later upgrade; recovering is a manual
# decision. A cluster error fails here (set -e) rather than passing as "no release".
check_release_not_stuck() {
  stuck=$(helm list -n "$NAMESPACE" --pending --uninstalling -q --filter "^${RELEASE}\$")
  [ -z "$stuck" ] && return 0
  status=$(helm status "$RELEASE" -n "$NAMESPACE" | sed -n 's/^STATUS: //p')
  fail "The $RELEASE release is stuck in '$status' from an interrupted run." \
    "Recover by hand (README: Recover a stuck release), then deploy again:" \
    "  pending-install or uninstalling: helm -n $NAMESPACE uninstall $RELEASE" \
    "  pending-upgrade or pending-rollback: helm -n $NAMESPACE rollback $RELEASE"
}

# Registers the https repositories of the chart's dependencies that the server does not know yet, so a new server needs no
# manual step. helm dependency build finds a repository by its URL, under any name, so a URL already registered is
# left alone. A new one is named after the URL's first host label (grafana, open-telemetry, ...); without
# --force-update, a clash with a name used for another URL fails instead of repointing it for everything else on the
# server. helm dependency build refreshes the indexes itself.
register_repositories() {
  # "helm repo list" exits 1 when nothing is registered yet.
  known=$(helm repo list 2>/dev/null | awk 'NR > 1 { print $2 }') || known=""
  # helm dependency list reads Chart.yaml locally: NAME, VERSION, REPOSITORY, STATUS.
  for url in $(helm dependency list . | awk 'NR > 1 && NF >= 3 { print $3 }' | sort -u); do
    case "$url" in
      https://*) ;;
      # oci and local charts need no repository; @name and alias:name refer to one already registered by name.
      oci://*|file://*|@*|alias:*) continue ;;
      *) fail "A dependency names a repository this script cannot register: $url (use https, oci, file or @name)" ;;
    esac
    if printf '%s\n' "$known" | grep -qxF -e "$url" -e "${url%/}" -e "${url%/}/"; then
      continue
    fi
    host=${url#https://}
    host=${host%%/*}
    host=${host%%:*}
    helm repo add "${host%%.*}" "$url"
  done
}

pick_kubectl
check_admin_secret
check_release_not_stuck
register_repositories
helm dependency build .
# No --create-namespace: sync-admin-secret.sh creates the namespace with the secret, and check_admin_secret needs both.
helm upgrade --install "$RELEASE" . -n "$NAMESPACE" -f values-ovh.yaml --atomic --timeout "$HELM_TIMEOUT"
