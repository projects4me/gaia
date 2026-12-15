#!/bin/sh
# Shared by the chart's server scripts (deploy.sh, sync-admin-secret.sh, sync-postgres-exporter-secret.sh,
# reset-admin-password.sh): sourced, not run.
#
# @license AGPLv3
# shellcheck disable=SC2034  # the variables are used by the scripts that source this file

# Must match the namespace the workflow deploys to, and grafana.admin.existingSecret in values.yaml.
NAMESPACE=observability
ADMIN_SECRET=grafana-admin
# The Postgres exporters' password (README: Postgres exporter). Must match postgres-exporter-<env>.config.datasource
# .passwordSecret in values.yaml.
EXPORTER_SECRET=postgres-exporter
EXPORTER_SECRET_KEY=password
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

# Reads a password, one line, from standard input into PASSWORD. It is passed on through pipes only, never as an
# argument: arguments are visible in the server's process list. Rejects input that would silently change the password
# (a second line, a carriage return) and passwords shorter than MIN_PASSWORD_LENGTH (Grafana's policy may refuse them).
# Arguments name it in errors: what it is (default: the admin password) and the repository secret it comes from
# (default: GRAFANA_ADMIN_PASSWORD).
read_password() {
  what=${1:-The admin password}
  source_secret=${2:-GRAFANA_ADMIN_PASSWORD}
  # read returns non-zero at end of input without a newline, but still sets the variable.
  IFS= read -r PASSWORD || true
  # Empty lines after it (a secret pasted with a final newline) are harmless; a second non-empty line is not.
  while IFS= read -r extra || [ -n "${extra:-}" ]; do
    [ -z "$extra" ] || fail "$what must be a single line ($source_secret has more than one)."
    extra=""
  done
  cr=$(printf '\r')
  case "$PASSWORD" in
    *"$cr"*) fail "$what contains a carriage return (pasted with Windows line endings?)." ;;
  esac
  [ -n "$PASSWORD" ] || fail "No password on standard input ($source_secret empty?)."
  [ "${#PASSWORD}" -ge "$MIN_PASSWORD_LENGTH" ] ||
    fail "$what must be at least $MIN_PASSWORD_LENGTH characters."
}
