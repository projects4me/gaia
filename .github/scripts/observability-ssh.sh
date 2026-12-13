#!/usr/bin/env bash
# Runs one of the observability chart's server scripts over SSH with the Grafana admin password on standard input.
# Plain ssh, not ssh-action: ssh-action passes values inside the remote command, which the server's process list
# shows for the whole run. The host key is pinned (OVH_KNOWN_HOSTS), so the password is never sent to a server that
# merely claims to be ours.
#
# Usage (from .github/workflows/cd-observability.yml): observability-ssh.sh <script in the chart directory>
# Environment: OVH_HOST, OVH_USERNAME, OVH_KEY, OVH_PORT (optional, 22), OVH_KNOWN_HOSTS, CHART_PATH,
# KUBECONFIG_PATH, GRAFANA_ADMIN_PASSWORD.
#
# @license AGPLv3

set -euo pipefail
script=${1:?usage: observability-ssh.sh <script>}

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
printf '%s\n' "$OVH_KEY" > "$dir/key"
printf '%s\n' "$OVH_KNOWN_HOSTS" > "$dir/known_hosts"
chmod 600 "$dir/key"

# %q quoting is for bash, the deploy user's login shell on the server.
remote=$(printf 'cd %q && KUBECONFIG=%q sh ./%q' "$CHART_PATH" "$KUBECONFIG_PATH" "$script")
printf '%s\n' "$GRAFANA_ADMIN_PASSWORD" |
  ssh -i "$dir/key" -p "${OVH_PORT:-22}" \
    -o BatchMode=yes -o IdentitiesOnly=yes -o ConnectTimeout=30 \
    -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$dir/known_hosts" \
    "$OVH_USERNAME@$OVH_HOST" "$remote"
