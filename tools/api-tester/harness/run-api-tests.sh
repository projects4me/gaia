#!/usr/bin/env bash
# Run portable api-tester against any already-running API.
# Does NOT start containers or prepare databases — pass --base-uri.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"

MODES=()
FILTER="${FILTER:-}"
BASE_URI="${BASE_URI:-}"
HERMES_URL="${HERMES_URL:-}"
MAIL_URL="${MAIL_URL:-}"
RECORD_BODIES=""
FIXTURES="${FIXTURES:-$ROOT_DIR/tools/api-tester/fixtures/default.json}"
REPORT=""

usage() {
  cat <<'HELP'
Usage:
  ./tools/api-tester/harness/run-api-tests.sh --base-uri <url> [options]

Required:
  --base-uri <url>                    Running API base URI (local, staging, or production)

Options:
  --mode <client|backend|acl|live|mail|search|search-semantic>[,<mode>...]
                                      API catalog(s) to run (repeatable; default: backend)
  --hermes-url <url>                  Live Hermes URL (required for live happy-path cases)
  --mail-url <url>                    SMTP sink (Mailpit) HTTP API URL (required for --mode mail)
                                      (--mode search needs the search fixture: harness/seed-search.sh)
                                      (--mode search-semantic also needs a test API that reaches Ares:
                                      TEST_SERVICE=gaia-test-ares harness/use-test-db.sh)
  --filter <text|a|b>                 Optional filter (supports OR with |)
  --report <file>                     Report output path (single --mode only)
  --record-bodies                     Record each case's status, content type and body in the report
  --fixtures <file>                   Fixtures file path
  --help                              Show this help

This script only runs api-tester. It does not start gaia/gaia-test or prepare DBs.

Optional local env helpers (separate):
  ./tools/api-tester/harness/prepare-test-db.sh   # seed pr4m_test + write fixtures
  ./tools/api-tester/harness/use-test-db.sh       # start local gaia-test on :8081

Examples:
  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode backend
  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode acl
  ./tools/api-tester/harness/run-api-tests.sh --base-uri https://api.staging.example.com --mode client
  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode client,backend,acl
  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode live --hermes-url http://localhost:9001
  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8082 --mode live --filter fail-open
  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode mail --mail-url http://localhost:8025
HELP
}

append_modes() {
  local value="${1:-}"
  local part
  IFS=',' read -ra parts <<< "$value"
  for part in "${parts[@]}"; do
    part="${part// /}"
    [[ -n "$part" ]] && MODES+=("$part")
  done
}

dedupe_modes() {
  local seen=()
  local unique=()
  local mode seen_mode

  for mode in "${MODES[@]}"; do
    for seen_mode in "${seen[@]:-}"; do
      if [[ "$seen_mode" == "$mode" ]]; then
        continue 2
      fi
    done
    seen+=("$mode")
    unique+=("$mode")
  done

  MODES=("${unique[@]}")
}

resolve_mode_paths() {
  local mode="$1"
  case "$mode" in
    client|frontend)
      echo "$ROOT_DIR/tools/api-tester/apis/client|$ROOT_DIR/output/api-tester-client-report.json"
      ;;
    backend)
      echo "$ROOT_DIR/tools/api-tester/apis/backend.json|$ROOT_DIR/output/api-tester-backend-report.json"
      ;;
    acl)
      echo "$ROOT_DIR/tools/api-tester/apis/acl|$ROOT_DIR/output/api-tester-acl-report.json"
      ;;
    live)
      echo "$ROOT_DIR/tools/api-tester/apis/live.json|$ROOT_DIR/output/api-tester-live-report.json"
      ;;
    mail)
      echo "$ROOT_DIR/tools/api-tester/apis/mail.json|$ROOT_DIR/output/api-tester-mail-report.json"
      ;;
    search)
      echo "$ROOT_DIR/tools/api-tester/apis/search.json|$ROOT_DIR/output/api-tester-search-report.json"
      ;;
    search-semantic)
      echo "$ROOT_DIR/tools/api-tester/apis/search-semantic.json|$ROOT_DIR/output/api-tester-search-semantic-report.json"
      ;;
    *)
      echo "Invalid --mode: $mode (expected client|backend|acl|live|mail|search|search-semantic)" >&2
      return 1
      ;;
  esac
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --mode)
      append_modes "${2:-}"
      shift 2
      ;;
    --filter)
      FILTER="${2:-}"
      shift 2
      ;;
    --report)
      REPORT="${2:-}"
      shift 2
      ;;
    --record-bodies)
      RECORD_BODIES=1
      shift
      ;;
    --base-uri)
      BASE_URI="${2:-}"
      shift 2
      ;;
    --hermes-url)
      HERMES_URL="${2:-}"
      shift 2
      ;;
    --mail-url)
      MAIL_URL="${2:-}"
      shift 2
      ;;
    --fixtures)
      FIXTURES="${2:-}"
      shift 2
      ;;
    --help)
      usage
      exit 0
      ;;
    *)
      echo "Unknown option: $1" >&2
      usage
      exit 1
      ;;
  esac
done

if [[ -z "$BASE_URI" ]]; then
  echo "Missing required --base-uri <url>" >&2
  echo "Example: --base-uri http://localhost:8081" >&2
  usage
  exit 1
fi

# Normalize trailing slash
BASE_URI="${BASE_URI%/}"
HERMES_URL="${HERMES_URL%/}"
MAIL_URL="${MAIL_URL%/}"

if [[ ${#MODES[@]} -eq 0 ]]; then
  MODES=(backend)
fi

dedupe_modes

if [[ ${#MODES[@]} -gt 1 && -n "$REPORT" ]]; then
  echo "--report can only be used with a single --mode" >&2
  exit 1
fi

if [[ ! -f "$FIXTURES" ]]; then
  echo "Fixtures file not found: $FIXTURES" >&2
  exit 1
fi

echo "==> api-tester"
echo "    modes: ${MODES[*]}"
echo "    base-uri: $BASE_URI"
echo "    fixtures: $FIXTURES"
[[ -n "$HERMES_URL" ]] && echo "    hermes-url: $HERMES_URL"
[[ -n "$MAIL_URL" ]] && echo "    mail-url: $MAIL_URL"
[[ -n "$FILTER" ]] && echo "    filter: $FILTER"

OVERALL_STATUS=0
for mode in "${MODES[@]}"; do
  paths="$(resolve_mode_paths "$mode")"
  APIS="${paths%%|*}"
  DEFAULT_REPORT="${paths#*|}"
  MODE_REPORT="${REPORT:-$DEFAULT_REPORT}"

  if [[ ! -f "$APIS" && ! -d "$APIS" ]]; then
    echo "APIs file or directory not found for mode '$mode': $APIS" >&2
    exit 1
  fi

  echo
  echo "==> running mode: $mode"
  echo "    apis: $APIS"
  echo "    report: $MODE_REPORT"

  ARGS=(
    run
    --base-uri "$BASE_URI"
    --apis "$APIS"
    --fixtures "$FIXTURES"
    --report "$MODE_REPORT"
  )
  if [[ -n "$FILTER" ]]; then
    ARGS+=(--filter "$FILTER")
  fi
  if [[ -n "$HERMES_URL" ]]; then
    ARGS+=(--hermes-url "$HERMES_URL")
  fi
  if [[ -n "$MAIL_URL" ]]; then
    ARGS+=(--mail-url "$MAIL_URL")
  fi
  if [[ -n "$RECORD_BODIES" ]]; then
    ARGS+=(--record-bodies)
  fi

  set +e
  php "$ROOT_DIR/tools/api-tester/bin/api-tester" "${ARGS[@]}"
  STATUS=$?
  set -e

  if [[ "$STATUS" -ne 0 ]]; then
    OVERALL_STATUS=1
  fi
done

exit "$OVERALL_STATUS"
