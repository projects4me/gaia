#!/usr/bin/env bash
# Runs one of the observability chart's server scripts over SSH with a secret on standard input: the Grafana admin
# password unless the second argument names another variable.
# Plain ssh, not ssh-action: ssh-action passes values inside the remote command, which the server's process list
# shows for the whole run. The host key is pinned (OVH_KNOWN_HOSTS), so the password is never sent to a server that
# merely claims to be ours.
#
# Usage (from .github/workflows/cd-observability.yml):
#   observability-ssh.sh <script in the chart directory> [<variable to send, default GRAFANA_ADMIN_PASSWORD>]
# Environment: OVH_HOST, OVH_USERNAME, OVH_KEY, OVH_PORT (optional, 22), OVH_KNOWN_HOSTS, CHART_PATH,
# KUBECONFIG_PATH and the variable sent.
#
# @license AGPLv3

set -euo pipefail
script=${1:?usage: observability-ssh.sh <script> [<variable>]}
secret_var=${2:-GRAFANA_ADMIN_PASSWORD}
case "$secret_var" in
  GRAFANA_ADMIN_PASSWORD|POSTGRES_EXPORTER_PASSWORD) ;;
  *) echo "observability-ssh.sh: will not send $secret_var" >&2; exit 2 ;;
esac

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
printf '%s\n' "$OVH_KEY" > "$dir/key"
printf '%s\n' "$OVH_KNOWN_HOSTS" > "$dir/known_hosts"
chmod 600 "$dir/key"

# %q quoting is for bash, the deploy user's login shell on the server.
remote=$(printf 'cd %q && KUBECONFIG=%q sh ./%q' "$CHART_PATH" "$KUBECONFIG_PATH" "$script")
printf '%s\n' "${!secret_var}" |
  ssh -i "$dir/key" -p "${OVH_PORT:-22}" \
    -o BatchMode=yes -o IdentitiesOnly=yes -o ConnectTimeout=30 \
    -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$dir/known_hosts" \
    "$OVH_USERNAME@$OVH_HOST" "$remote"
