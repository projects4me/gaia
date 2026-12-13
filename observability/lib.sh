#!/bin/sh
# Shared by the chart's server scripts (deploy.sh, sync-admin-secret.sh, reset-admin-password.sh): sourced, not run.
#
# @license AGPLv3
# shellcheck disable=SC2034  # the variables are used by the scripts that source this file

# Must match the namespace the workflow deploys to, and grafana.admin.existingSecret in values.yaml.
NAMESPACE=observability
ADMIN_SECRET=grafana-admin
# Grafana's first user (id 1), created from the secret's admin-user when Grafana first creates its database. The
# password reset always targets that user.
ADMIN_USER="admin"
GRAFANA_DEPLOYMENT=grafana
GRAFANA_CONTAINER=grafana
MIN_PASSWORD_LENGTH=12

fail() {
  for line in "$@"; do echo "$line" >&2; done
  exit 1
}

# kubectl may exist only as an interactive alias; k3s ships its own.
pick_kubectl() {
  if command -v kubectl >/dev/null 2>&1; then
    KUBECTL=kubectl
  elif command -v k3s >/dev/null 2>&1; then
    KUBECTL="k3s kubectl"
  else
    fail "Neither kubectl nor k3s is on the PATH of this non-interactive shell."
  fi
}

# Reads the admin password, one line, from standard input into PASSWORD. It is passed on through pipes only, never as
# an argument: arguments are visible in the server's process list. Rejects input that would silently change the
# password (a second line, a carriage return) and passwords Grafana's policy may refuse.
read_password() {
  # read returns non-zero at end of input without a newline, but still sets the variable.
  IFS= read -r PASSWORD || true
  # Empty lines after it (a secret pasted with a final newline) are harmless; a second non-empty line is not.
  while IFS= read -r extra || [ -n "${extra:-}" ]; do
    [ -z "$extra" ] || fail "The admin password must be a single line (GRAFANA_ADMIN_PASSWORD has more than one)."
    extra=""
  done
  cr=$(printf '\r')
  case "$PASSWORD" in
    *"$cr"*) fail "The admin password contains a carriage return (pasted with Windows line endings?)." ;;
  esac
  [ -n "$PASSWORD" ] || fail "No password on standard input (GRAFANA_ADMIN_PASSWORD empty?)."
  [ "${#PASSWORD}" -ge "$MIN_PASSWORD_LENGTH" ] ||
    fail "The admin password must be at least $MIN_PASSWORD_LENGTH characters."
}
