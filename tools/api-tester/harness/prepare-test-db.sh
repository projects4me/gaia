#!/usr/bin/env bash
# Gaia-specific harness (not part of portable black-box core).
# Creates pr4m_test with same structure as pr4m, copies ACL/oauth baseline,
# seeds deterministic rows, and writes fixtures for api-tester.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
PG_CONTAINER="${PG_CONTAINER:-postgres-dev}"
SOURCE_DB="${SOURCE_DB:-pr4m}"
TEST_DB="${TEST_DB:-pr4m_test}"
PG_USER="${PG_USER:-nouman}"
PGPORT="${PGPORT:-5432}"
FIXTURES_OUT="${FIXTURES_OUT:-$ROOT_DIR/tools/api-tester/fixtures/default.json}"
SCHEMA_DUMP="/tmp/${SOURCE_DB}_schema_$$.sql"

# PGHOST set => talk to Postgres over TCP (CI). Else docker exec (local compose).
if [[ -n "${PGHOST:-}" ]]; then
  echo "==> Using Postgres TCP ${PGHOST}:${PGPORT} (user=${PG_USER})"
  psql_db() {
    local db="$1"; shift
    PGPASSWORD="${PGPASSWORD:-}" psql -h "$PGHOST" -p "$PGPORT" -U "$PG_USER" -d "$db" "$@"
  }
  pg_dump_db() {
    local db="$1"; shift
    PGPASSWORD="${PGPASSWORD:-}" pg_dump -h "$PGHOST" -p "$PGPORT" -U "$PG_USER" -d "$db" "$@"
  }
  scrub_dump() {
    sed -i \
      -e '/^\\restrict /d' \
      -e '/^\\unrestrict /d' \
      -e '/^CREATE SCHEMA /d' \
      -e '/^CREATE SCHEMA IF NOT EXISTS /d' \
      "$1"
  }
  rm_dump() { rm -f "$1"; }
  copy_table_data() {
    local table="$1"
    pg_dump_db "$SOURCE_DB" --data-only --no-owner --column-inserts -t "public.$table" \
      | sed -e '/^\\restrict /d' -e '/^\\unrestrict /d' \
      | psql_db "$TEST_DB" -v ON_ERROR_STOP=1 >/dev/null
  }
  copy_csv() {
    local src_sql="$1"
    local dst_sql="$2"
    psql_db "$SOURCE_DB" -Atc "$src_sql" | psql_db "$TEST_DB" -c "$dst_sql" >/dev/null
  }
else
  echo "==> Checking container: $PG_CONTAINER"
  docker ps --format '{{.Names}}' | grep -qx "$PG_CONTAINER" || {
    echo "Postgres container not running: $PG_CONTAINER" >&2
    echo "Or set PGHOST for TCP mode (CI)." >&2
    exit 1
  }
  psql_db() {
    local db="$1"; shift
    docker exec -i "$PG_CONTAINER" psql -U "$PG_USER" -d "$db" "$@"
  }
  pg_dump_db() {
    local db="$1"; shift
    docker exec "$PG_CONTAINER" pg_dump -U "$PG_USER" -d "$db" "$@"
  }
  scrub_dump() {
    docker exec "$PG_CONTAINER" sh -c "sed -i \
      -e '/^\\\\restrict /d' \
      -e '/^\\\\unrestrict /d' \
      -e '/^CREATE SCHEMA /d' \
      -e '/^CREATE SCHEMA IF NOT EXISTS /d' \
      '$1'"
  }
  rm_dump() {
    docker exec "$PG_CONTAINER" rm -f "$1"
  }
  copy_table_data() {
    local table="$1"
    docker exec "$PG_CONTAINER" sh -c \
      "pg_dump -U '$PG_USER' -d '$SOURCE_DB' --data-only --no-owner --column-inserts -t 'public.$table' \
       | sed -e '/^\\\\restrict /d' -e '/^\\\\unrestrict /d' \
       | psql -U '$PG_USER' -d '$TEST_DB' -v ON_ERROR_STOP=1" >/dev/null
  }
  copy_csv() {
    local src_sql="$1"
    local dst_sql="$2"
    docker exec -i "$PG_CONTAINER" \
      env PGUSER="$PG_USER" SOURCE_DB="$SOURCE_DB" TEST_DB="$TEST_DB" SRC_SQL="$src_sql" DST_SQL="$dst_sql" \
      bash -lc 'psql -U "$PGUSER" -d "$SOURCE_DB" -Atc "$SRC_SQL" | psql -U "$PGUSER" -d "$TEST_DB" -c "$DST_SQL"' >/dev/null
  }
fi

echo "==> Ensuring database exists: $TEST_DB"
psql_db postgres -v ON_ERROR_STOP=1 <<SQL
SELECT 'CREATE DATABASE ${TEST_DB} OWNER ${PG_USER}'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '${TEST_DB}')\gexec
SQL

echo "==> Dumping schema from $SOURCE_DB (public + auth)"
pg_dump_db "$SOURCE_DB" \
  --schema-only --no-owner --no-privileges \
  -n public -n auth \
  -f "$SCHEMA_DUMP"
scrub_dump "$SCHEMA_DUMP"

echo "==> Recreating schemas in $TEST_DB"
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 <<SQL
DROP SCHEMA IF EXISTS public CASCADE;
DROP SCHEMA IF EXISTS auth CASCADE;
CREATE SCHEMA public AUTHORIZATION ${PG_USER};
CREATE SCHEMA auth AUTHORIZATION ${PG_USER};
CREATE EXTENSION IF NOT EXISTS "uuid-ossp" WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;
SQL

psql_db "$TEST_DB" -v ON_ERROR_STOP=1 -f "$SCHEMA_DUMP"
rm_dump "$SCHEMA_DUMP"

echo "==> Patching auth helpers/policies in $TEST_DB for seeded test user"
# Note: pr4m dump hardcodes a production user id in auth helpers/RLS.
# For pr4m_test we bind them to the seeded api-tester user so issue reads work
# without changing application auth semantics.
# Action-based RBAC: permissions use resourceName (e.g. issue.get) + allowed.
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 <<'SQL'
CREATE OR REPLACE FUNCTION auth.access_level(
  p_user_id text,
  p_project_id text,
  p_entity text,
  p_action text
)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
AS $function$
DECLARE
  lvl int := 0;
  resource_name text;
  action_name text;
BEGIN
  IF p_user_id IS NULL THEN RETURN 0; END IF;

  action_name := CASE p_action
    WHEN 'readF' THEN 'get'
    WHEN 'createF' THEN 'create'
    WHEN 'updateF' THEN 'update'
    WHEN 'deleteF' THEN 'delete'
    ELSE lower(p_action)
  END;
  resource_name := lower(p_entity) || '.' || action_name;

  SELECT COALESCE(MAX(CASE WHEN p.allowed = 1 THEN 9 ELSE 0 END), 0)
    INTO lvl
  FROM user_roles ur
  JOIN permissions p ON p."roleId" = ur."roleId"
  WHERE ur."userId" = p_user_id
    AND ur.deleted = false
    AND p."resourceName" = resource_name;

  RETURN lvl;
END;
$function$;

CREATE OR REPLACE FUNCTION auth.accessible_projects_for_issue_read()
RETURNS TABLE(project_id text, read_level integer)
LANGUAGE sql
STABLE
SECURITY DEFINER
AS $function$
  SELECT m."projectId", MAX(CASE WHEN p.allowed = 1 THEN 9 ELSE 0 END)
  FROM memberships m
  JOIN user_roles ur ON ur."userId" = m."userId"
  JOIN permissions p ON p."roleId" = ur."roleId"
  WHERE m."userId" = 'api-test-user-0001'
    AND ur.deleted = false
    AND p."resourceName" = 'issue.get'
  GROUP BY m."projectId";
$function$;

CREATE OR REPLACE FUNCTION auth.can_access_issue(
  p_issue_id text,
  p_project_id text,
  p_assignee text,
  p_created_user text,
  p_action text DEFAULT 'readF'::text
)
RETURNS boolean
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
AS $function$
DECLARE
  uid text := 'api-test-user-0001';
  lvl int;
BEGIN
  lvl := auth.access_level(uid, p_project_id, 'Issue', p_action);

  IF lvl = 9 THEN RETURN true; END IF;
  IF lvl = 0 THEN RETURN false; END IF;
  IF lvl = 1 THEN RETURN p_assignee = uid; END IF;
  IF lvl >= 2 THEN RETURN true; END IF;

  RETURN false;
END;
$function$;

DROP POLICY IF EXISTS issues_select ON issues;
CREATE POLICY issues_select ON issues
FOR SELECT
USING (
  (("projectId")::text IN (
    SELECT accessible_projects_for_issue_read.project_id
    FROM auth.accessible_projects_for_issue_read() accessible_projects_for_issue_read(project_id, read_level)
    WHERE accessible_projects_for_issue_read.read_level >= 2
  ))
  OR
  (
    (("projectId")::text IN (
      SELECT accessible_projects_for_issue_read.project_id
      FROM auth.accessible_projects_for_issue_read() accessible_projects_for_issue_read(project_id, read_level)
      WHERE accessible_projects_for_issue_read.read_level = 1
    ))
    AND ((assignee)::text = 'api-test-user-0001'::text)
  )
);
SQL

echo "==> Copying ACL/oauth + catalog baseline data from $SOURCE_DB"
# resources table removed in action-based RBAC; permissions are seeded below.
BASELINE_TABLES=(oauth_clients roles permissions acl_controllers)
for table in "${BASELINE_TABLES[@]}"; do
  echo "    - $table"
  copy_table_data "$table"
done

echo "==> Copying system issue_types / issue_statuses from $SOURCE_DB (as seen in pr4m)"
copy_csv   "COPY (SELECT id,name,\"dateCreated\",\"dateModified\",deleted,description,\"createdUser\",\"modifiedUser\",system,\"projectId\",\"createdUserName\",\"modifiedUserName\" FROM issue_types WHERE system=1 AND deleted=0) TO STDOUT WITH CSV"   "COPY issue_types (id,name,\"dateCreated\",\"dateModified\",deleted,description,\"createdUser\",\"modifiedUser\",system,\"projectId\",\"createdUserName\",\"modifiedUserName\") FROM STDIN WITH CSV"

copy_csv   "COPY (SELECT id,name,\"dateCreated\",\"dateModified\",deleted,description,\"createdUser\",\"createdUserName\",\"modifiedUser\",\"modifiedUserName\",system,\"projectId\",done FROM issue_statuses WHERE system=1 AND deleted=0) TO STDOUT WITH CSV"   "COPY issue_statuses (id,name,\"dateCreated\",\"dateModified\",deleted,description,\"createdUser\",\"createdUserName\",\"modifiedUser\",\"modifiedUserName\",system,\"projectId\",done) FROM STDIN WITH CSV"

echo "==> Seeding issue status colours and order (db/seeds/issue_statuses.sql)"
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 < "$ROOT_DIR/db/seeds/issue_statuses.sql" >/dev/null

echo "==> Seeding application settings (db/seeds/settings.sql)"
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 < "$ROOT_DIR/db/seeds/settings.sql" >/dev/null

echo "==> Seeding translations (db/seeds/translations.sql)"
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 < "$ROOT_DIR/db/seeds/translations.sql" >/dev/null

echo "==> Marking OAuth client kinds (db/seeds/oauth_client_kinds.sql)"
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 < "$ROOT_DIR/db/seeds/oauth_client_kinds.sql" >/dev/null

echo "==> Seeding deterministic fixture entities modeled on pr4m patterns"
# password hash for: unit-testing
# Patterns mirrored from pr4m:
# - accountStatus = 'active' (lowercase)
# - membership.projectId for project membership
# - user_roles for application-wide role assignment
# - Admin roleId = '1' for seeded user_roles (Global role retired — D-050)
# - system issue types/statuses from copied catalog
# - project name STARTS A/P for query DSL coverage
psql_db "$TEST_DB" -v ON_ERROR_STOP=1 <<'SQL'
BEGIN;

-- Resolve system status/type from copied catalogs
DO $$
DECLARE
  v_bug_type text;
  v_new_status text;
BEGIN
  SELECT id INTO v_bug_type FROM issue_types WHERE system = 1 AND name IN ('bug', 'Bug') AND deleted = 0 LIMIT 1;
  IF v_bug_type IS NULL THEN
    SELECT id INTO v_bug_type FROM issue_types WHERE system = 1 AND deleted = 0 ORDER BY id LIMIT 1;
  END IF;

  SELECT id INTO v_new_status FROM issue_statuses WHERE system = 1 AND name = 'new' AND deleted = 0 LIMIT 1;
  IF v_new_status IS NULL THEN
    SELECT id INTO v_new_status FROM issue_statuses WHERE system = 1 AND deleted = 0 ORDER BY id LIMIT 1;
  END IF;

  CREATE TEMP TABLE seed_ctx (
    bug_type text,
    new_status text
  ) ON COMMIT DROP;
  INSERT INTO seed_ctx VALUES (v_bug_type, v_new_status);
END $$;

-- Remove leftover runtime tags from previous api-tester runs (unique on tag).
-- Soft-deleted rows still occupy the unique index, so hard-delete by prefix.
DELETE FROM tags
WHERE tag LIKE 'api-tester-tag%';

INSERT INTO users (
  id, password, email, name, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "accountStatus", "failedLoginAttempts"
) VALUES (
  'api-test-user-0001',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester@example.com',
  'API Tester',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Secondary member used for disposable membership mutations (not the auth user)
  'api-test-user-0002',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-member@example.com',
  'API Tester Member',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Restricted ACL user: child modules allowed, project.get denied
  'api-test-user-acl-np',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-noproject@example.com',
  'API Tester ACL No Project',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Restricted ACL user: project allowed, issue denied (eager-rel omit coverage)
  'api-test-user-acl-pi',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-project@example.com',
  'API Tester ACL Project Only',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Field ACL user: issue+project allowed; selective field grants
  'api-test-user-acl-ff',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-fields@example.com',
  'API Tester ACL Fields',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Group ACL: project+comment allowed, conversationroom.get denied
  'api-test-user-acl-nc',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-noconv@example.com',
  'API Tester ACL No Conversation',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Project.get members (2): only member projects + child rows
  'api-test-user-acl-mem',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-members@example.com',
  'API Tester ACL Members',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
),
(
  -- Settings denied: issue status/type writes allowed, setting.get/update denied
  'api-test-user-acl-ns',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-nosetting@example.com',
  'API Tester ACL No Setting',
  0,
  'api-test-user-0001',
  'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
)
ON CONFLICT (id) DO UPDATE SET
  password = EXCLUDED.password,
  email = EXCLUDED.email,
  "accountStatus" = 'active',
  "failedLoginAttempts" = 0;

INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id)
VALUES (
  '1', 'projects4me', '06110fb83488715ca69057f4a7cedf93',
  'http://projects4me/', 'password refresh_token', 'application', NULL
)
ON CONFLICT (client_id) DO UPDATE SET
  client_secret = EXCLUDED.client_secret,
  grant_types = EXCLUDED.grant_types;

-- Projects: names start with A and P for STARTS operator coverage
INSERT INTO projects (
  id, name, "shortCode", type, "modifiedUser", deleted, status,
  "createdUser", "createdUserName", "modifiedUserName", done, "projectManager"
) VALUES
(
  'api-test-project-001', 'Alpha Test Project', 'ATP', 'software',
  'api-test-user-0001', 0, 'in_progress',
  'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001'
),
(
  'api-test-project-002', 'Projects4Me Mirror', 'P4MM', 'software',
  'api-test-user-0001', 0, 'new',
  'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001'
),
(
  'api-test-project-003', 'AI Limits Project', 'AILP', 'software',
  'api-test-user-0001', 0, 'new',
  'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001'
)
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, deleted = 0, status = EXCLUDED.status;

-- Project memberships
INSERT INTO memberships (
  id, "createdUser", "modifiedUser", "userId",
  "createdUserName", "modifiedUserName", "projectId"
) VALUES
(
  'api-test-membership-1', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-0001', 'API Tester', 'API Tester', 'api-test-project-001'
),
(
  'api-test-membership-2', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-0001', 'API Tester', 'API Tester', 'api-test-project-002'
),
(
  'api-test-membership-3', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-0001', 'API Tester', 'API Tester', 'api-test-project-003'
),
(
  'api-test-membership-mem', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-mem', 'API Tester', 'API Tester', 'api-test-project-001'
)
ON CONFLICT (id) DO UPDATE SET
  "userId" = EXCLUDED."userId",
  "projectId" = EXCLUDED."projectId";

-- Application-wide role assignment (Admin only; Global retired)
INSERT INTO user_roles (
  id, "createdUser", "modifiedUser", "userId", "roleId",
  "createdUserName", "modifiedUserName"
) VALUES
(
  'api-test-userrole-1', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-0001', '1', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET
  "userId" = EXCLUDED."userId",
  "roleId" = EXCLUDED."roleId";

-- Drop legacy Global assignment from older prepare runs.
DELETE FROM user_roles WHERE id = 'api-test-userrole-g';

-- Action-based ACL grants for the Admin role used by the test user.
-- Covers default RestController actions for modules exercised by api-tester.
DELETE FROM permissions
WHERE id LIKE 'atp-%'
   OR "roleId" = '1';

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
SELECT
  -- id is varchar(36): "atp-" (4) + md5 hex (32)
  'atp-' || md5('1:' || m.module || '.' || a.action),
  '1',
  m.module || '.' || a.action,
  1,
  NOW(),
  NOW()
FROM (
  VALUES
    ('activity'), ('comment'), ('conversationroom'), ('conversationroomcount'), ('issue'), ('issuetype'),
    ('issuestatus'), ('membership'), ('milestone'), ('project'), ('role'),
    ('permission'), ('tag'), ('tagged'), ('timelog'), ('user'), ('userskill'),
    ('userqualification'), ('wiki'), ('vote'), ('savedsearch'), ('upload'),
    ('systemsetting'), ('userrole'), ('doc'), ('doccontent'), ('docversionstate'), ('docversion'), ('docassist'), ('projectai'), ('idea'), ('ideamessage'), ('ideaplan'), ('ideaplanissue'), ('agent'), ('agentcredential'), ('serviceclient'), ('serviceenrollment'), ('serviceenrollmenttoken'), ('toolserver'), ('tool'), ('agenttool'), ('useridentity'), ('skill'), ('agentskill'), ('agentspec'), ('workflow'), ('workflownode'), ('workflowedge'), ('workflowreference'), ('workflowevent'), ('integrationconnector'), ('issuepriority'), ('workflowactorstep'), ('workflowrun'), ('workflowrunstep'), ('workspace'), ('repository'), ('workspacemember'), ('workspacemilestone'), ('issuelink'), ('chatroom'), ('converser'), ('doclink'), ('job'), ('jobattempt'), ('agentstate'), ('agentlesson'), ('runtoken'), ('capacitycalibration'), ('runattention')
) AS m(module)
CROSS JOIN (
  VALUES ('get'), ('create'), ('update'), ('delete')
) AS a(action);

-- Roles for group-based ACL api-tester scenarios
INSERT INTO roles (
  id, name, description, deleted, "createdUser", "modifiedUser", "createdUserName", "modifiedUserName"
) VALUES
(
  'api-test-role-acl-np', 'ACL No Project', 'issue/comment allowed, project.get denied', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
),
(
  'api-test-role-acl-pi', 'ACL Project Only', 'project allowed, issue.get denied', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
),
(
  'api-test-role-acl-ff', 'ACL Field Restricted', 'issue field ACL matrix for api-tester', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
),
(
  'api-test-role-acl-nc', 'ACL No Conversation', 'project+comment allowed, conversationroom.get denied', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
),
(
  'api-test-role-acl-mem', 'ACL Project Members', 'project.get=2 members scope', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
),
(
  'api-test-role-acl-ns', 'ACL No Setting', 'issuestatus/issuetype allowed, setting.* denied', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, deleted = 0;

DELETE FROM permissions WHERE id LIKE 'atp-acl-%' OR id LIKE 'atp-ff-%';
DELETE FROM user_roles WHERE id LIKE 'api-test-userrole-acl-%';

INSERT INTO user_roles (
  id, "createdUser", "modifiedUser", "userId", "roleId",
  "createdUserName", "modifiedUserName"
) VALUES
(
  'api-test-userrole-acl-np', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-np', 'api-test-role-acl-np', 'API Tester', 'API Tester'
),
(
  'api-test-userrole-acl-pi', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-pi', 'api-test-role-acl-pi', 'API Tester', 'API Tester'
),
(
  'api-test-userrole-acl-ff', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-ff', 'api-test-role-acl-ff', 'API Tester', 'API Tester'
),
(
  'api-test-userrole-acl-nc', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-nc', 'api-test-role-acl-nc', 'API Tester', 'API Tester'
),
(
  'api-test-userrole-acl-mem', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-mem', 'api-test-role-acl-mem', 'API Tester', 'API Tester'
),
(
  'api-test-userrole-acl-ns', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-ns', 'api-test-role-acl-ns', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET
  "userId" = EXCLUDED."userId",
  "roleId" = EXCLUDED."roleId";

-- No-project role: child modules allowed, project.get denied (group cascade deny)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-np-issue-get', 'api-test-role-acl-np', 'issue.get', 1, NOW(), NOW()),
  ('atp-acl-np-comment-get', 'api-test-role-acl-np', 'comment.get', 1, NOW(), NOW()),
  ('atp-acl-np-conv-get', 'api-test-role-acl-np', 'conversationroom.get', 1, NOW(), NOW()),
  ('atp-acl-np-project-get', 'api-test-role-acl-np', 'project.get', 0, NOW(), NOW()),
  -- Settings area: explicitly denied (missing grants are allowed in permissive mode).
  ('atp-acl-np-setting-get', 'api-test-role-acl-np', 'setting.get', 0, NOW(), NOW()),
  ('atp-acl-np-setting-update', 'api-test-role-acl-np', 'setting.update', 0, NOW(), NOW());

-- Project-only role: can read projects, cannot read issues (rel omit / related 403)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-pi-project-get', 'api-test-role-acl-pi', 'project.get', 1, NOW(), NOW()),
  ('atp-acl-pi-issue-get', 'api-test-role-acl-pi', 'issue.get', 0, NOW(), NOW()),
  ('atp-acl-pi-conv-get', 'api-test-role-acl-pi', 'conversationroom.get', 1, NOW(), NOW()),
  ('atp-acl-pi-comment-get', 'api-test-role-acl-pi', 'comment.get', 1, NOW(), NOW()),
  ('atp-acl-pi-user-get', 'api-test-role-acl-pi', 'user.get', 1, NOW(), NOW()),
  -- May start a test run and read workflow nodes, but not their settings.
  ('atp-acl-pi-workflowrun-create', 'api-test-role-acl-pi', 'workflowrun.create', 1, NOW(), NOW()),
  ('atp-acl-pi-workflownode-config-get', 'api-test-role-acl-pi', 'workflownode.config.get', 0, NOW(), NOW()),
  -- Docs D-005: a doc write needs doc.update.
  ('atp-acl-pi-doc-update', 'api-test-role-acl-pi', 'doc.update', 0, NOW(), NOW()),
  ('atp-acl-pi-tag-get', 'api-test-role-acl-pi', 'tag.get', 0, NOW(), NOW()),
  ('atp-acl-pi-tagged-create', 'api-test-role-acl-pi', 'tagged.create', 0, NOW(), NOW());

-- No-conversation role: project+comment allowed, conversationroom.get denied (multi-group)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-nc-project-get', 'api-test-role-acl-nc', 'project.get', 1, NOW(), NOW()),
  ('atp-acl-nc-issue-get', 'api-test-role-acl-nc', 'issue.get', 1, NOW(), NOW()),
  ('atp-acl-nc-comment-get', 'api-test-role-acl-nc', 'comment.get', 1, NOW(), NOW()),
  ('atp-acl-nc-conv-get', 'api-test-role-acl-nc', 'conversationroom.get', 0, NOW(), NOW());

-- Members-scope role: project.get=2; can read issues/comments in member projects only
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-mem-project-get', 'api-test-role-acl-mem', 'project.get', 2, NOW(), NOW()),
  ('atp-acl-mem-issue-get', 'api-test-role-acl-mem', 'issue.get', 1, NOW(), NOW()),
  ('atp-acl-mem-issue-create', 'api-test-role-acl-mem', 'issue.create', 1, NOW(), NOW()),
  ('atp-acl-mem-comment-get', 'api-test-role-acl-mem', 'comment.get', 1, NOW(), NOW()),
  ('atp-acl-mem-conv-get', 'api-test-role-acl-mem', 'conversationroom.get', 1, NOW(), NOW()),
  ('atp-acl-mem-convcount-get', 'api-test-role-acl-mem', 'conversationroomcount.get', 1, NOW(), NOW()),
  ('atp-acl-mem-doc-get', 'api-test-role-acl-mem', 'doc.get', 1, NOW(), NOW()),
  ('atp-acl-mem-doc-create', 'api-test-role-acl-mem', 'doc.create', 1, NOW(), NOW()),
  -- A doc editor that is no project admin: may edit docs, not delete them, not
  -- write content, and may lock only the docs it owns (Docs D-005).
  ('atp-acl-mem-doc-update', 'api-test-role-acl-mem', 'doc.update', 1, NOW(), NOW()),
  ('atp-acl-mem-doc-delete', 'api-test-role-acl-mem', 'doc.delete', 0, NOW(), NOW()),
  ('atp-acl-mem-project-update', 'api-test-role-acl-mem', 'project.update', 0, NOW(), NOW()),
  ('atp-acl-mem-doccontent-get', 'api-test-role-acl-mem', 'doccontent.get', 1, NOW(), NOW()),
  ('atp-acl-mem-doccontent-create', 'api-test-role-acl-mem', 'doccontent.create', 1, NOW(), NOW()),
  ('atp-acl-mem-doccontent-update', 'api-test-role-acl-mem', 'doccontent.update', 0, NOW(), NOW()),
  -- Not the Clio agent's role: no proactive Docassist runs, and no way around doccontent.update (D-075 any-of).
  ('atp-acl-mem-docassist-create', 'api-test-role-acl-mem', 'docassist.create', 0, NOW(), NOW()),
  ('atp-acl-mem-idea-get', 'api-test-role-acl-mem', 'idea.get', 1, NOW(), NOW()),
  ('atp-acl-mem-idea-create', 'api-test-role-acl-mem', 'idea.create', 1, NOW(), NOW()),
  ('atp-acl-mem-ideamessage-get', 'api-test-role-acl-mem', 'ideamessage.get', 1, NOW(), NOW()),
  ('atp-acl-mem-ideamessage-create', 'api-test-role-acl-mem', 'ideamessage.create', 1, NOW(), NOW()),
  ('atp-acl-mem-ideaplan-get', 'api-test-role-acl-mem', 'ideaplan.get', 1, NOW(), NOW()),
  ('atp-acl-mem-ideaplan-create', 'api-test-role-acl-mem', 'ideaplan.create', 1, NOW(), NOW()),
  ('atp-acl-mem-ideaplanissue-get', 'api-test-role-acl-mem', 'ideaplanissue.get', 1, NOW(), NOW()),
  ('atp-acl-mem-ideaplanissue-create', 'api-test-role-acl-mem', 'ideaplanissue.create', 1, NOW(), NOW()),
  ('atp-acl-mem-tag-get', 'api-test-role-acl-mem', 'tag.get', 1, NOW(), NOW()),
  ('atp-acl-mem-tag-create', 'api-test-role-acl-mem', 'tag.create', 1, NOW(), NOW()),
  ('atp-acl-mem-tagged-get', 'api-test-role-acl-mem', 'tagged.get', 1, NOW(), NOW()),
  ('atp-acl-mem-tagged-create', 'api-test-role-acl-mem', 'tagged.create', 1, NOW(), NOW());

-- No-setting role: full issuestatus/issuetype access, setting.* denied.
-- System statuses/types (system = 1) are settings: writes need setting.update.
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-ns-project-get', 'api-test-role-acl-ns', 'project.get', 1, NOW(), NOW()),
  ('atp-acl-ns-project-update', 'api-test-role-acl-ns', 'project.update', 1, NOW(), NOW()),
  ('atp-acl-ns-status-get', 'api-test-role-acl-ns', 'issuestatus.get', 1, NOW(), NOW()),
  ('atp-acl-ns-status-create', 'api-test-role-acl-ns', 'issuestatus.create', 1, NOW(), NOW()),
  ('atp-acl-ns-status-update', 'api-test-role-acl-ns', 'issuestatus.update', 1, NOW(), NOW()),
  ('atp-acl-ns-status-delete', 'api-test-role-acl-ns', 'issuestatus.delete', 1, NOW(), NOW()),
  ('atp-acl-ns-type-get', 'api-test-role-acl-ns', 'issuetype.get', 1, NOW(), NOW()),
  ('atp-acl-ns-type-create', 'api-test-role-acl-ns', 'issuetype.create', 1, NOW(), NOW()),
  ('atp-acl-ns-type-update', 'api-test-role-acl-ns', 'issuetype.update', 1, NOW(), NOW()),
  ('atp-acl-ns-type-delete', 'api-test-role-acl-ns', 'issuetype.delete', 1, NOW(), NOW()),
  ('atp-acl-ns-setting-get', 'api-test-role-acl-ns', 'setting.get', 0, NOW(), NOW()),
  ('atp-acl-ns-setting-update', 'api-test-role-acl-ns', 'setting.update', 0, NOW(), NOW()),
  -- May start a test run but not read the workflow nodes it would show.
  ('atp-acl-ns-workflowrun-create', 'api-test-role-acl-ns', 'workflowrun.create', 1, NOW(), NOW()),
  ('atp-acl-ns-workflownode-get', 'api-test-role-acl-ns', 'workflownode.get', 0, NOW(), NOW());

-- Field ACL role: module access + field matrix
-- subject = None (0/0/0)
-- description = write implies read (get=0, create/update=1)
-- priority = Read Only (get=1, create/update=0)
-- project.name.get = 0 (related clause field deny)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-ff-issue-get', 'api-test-role-acl-ff', 'issue.get', 1, NOW(), NOW()),
  ('atp-ff-workflowrun-create', 'api-test-role-acl-ff', 'workflowrun.create', 1, NOW(), NOW()),
  ('atp-ff-issue-create', 'api-test-role-acl-ff', 'issue.create', 1, NOW(), NOW()),
  ('atp-ff-issue-update', 'api-test-role-acl-ff', 'issue.update', 1, NOW(), NOW()),
  ('atp-ff-project-get', 'api-test-role-acl-ff', 'project.get', 1, NOW(), NOW()),
  ('atp-ff-isub-get', 'api-test-role-acl-ff', 'issue.subject.get', 0, NOW(), NOW()),
  ('atp-ff-isub-create', 'api-test-role-acl-ff', 'issue.subject.create', 0, NOW(), NOW()),
  ('atp-ff-isub-update', 'api-test-role-acl-ff', 'issue.subject.update', 0, NOW(), NOW()),
  ('atp-ff-idesc-get', 'api-test-role-acl-ff', 'issue.description.get', 0, NOW(), NOW()),
  ('atp-ff-idesc-create', 'api-test-role-acl-ff', 'issue.description.create', 1, NOW(), NOW()),
  ('atp-ff-idesc-update', 'api-test-role-acl-ff', 'issue.description.update', 1, NOW(), NOW()),
  ('atp-ff-ipri-get', 'api-test-role-acl-ff', 'issue.priority.get', 1, NOW(), NOW()),
  ('atp-ff-ipri-create', 'api-test-role-acl-ff', 'issue.priority.create', 0, NOW(), NOW()),
  ('atp-ff-ipri-update', 'api-test-role-acl-ff', 'issue.priority.update', 0, NOW(), NOW()),
  ('atp-ff-pname-get', 'api-test-role-acl-ff', 'project.name.get', 0, NOW(), NOW());

-- ACL controller entry for user (mirrors pr4m acl_controllers.relatedTo='user')
INSERT INTO acl_controllers (
  id, "relatedId", "relatedTo", lft, rht, deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName"
) VALUES (
  'api-test-acl-ctrl-01', 'api-test-user-0001', 'user', 0, 0, 0,
  'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET "relatedId" = EXCLUDED."relatedId", deleted = 0;

-- Project issue types (system = 0) for members-scope cases: one in the member's
-- project, one in a project the members user does not belong to.
INSERT INTO issue_types (
  id, name, deleted, "createdUser", "modifiedUser", system, "projectId",
  "createdUserName", "modifiedUserName"
) VALUES
(
  'api-test-issuetype-p1', 'API Test Member Type', 0, 'api-test-user-0001', 'api-test-user-0001',
  0, 'api-test-project-001', 'API Tester', 'API Tester'
),
(
  'api-test-issuetype-p2', 'API Test Other Type', 0, 'api-test-user-0001', 'api-test-user-0001',
  0, 'api-test-project-002', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET deleted = 0, "projectId" = EXCLUDED."projectId";

INSERT INTO milestones (
  id, name, deleted, "createdUser", "modifiedUser", status, "milestoneType", "projectId",
  "createdUserName", "modifiedUserName"
) VALUES
(
  'api-test-milestone-01', 'Sprint 1', 0, 'api-test-user-0001', 'api-test-user-0001',
  'in_progress', 'sprint', 'api-test-project-001', 'API Tester', 'API Tester'
),
(
  'api-test-milestone-02', 'Planned Release', 0, 'api-test-user-0001', 'api-test-user-0001',
  'planned', 'release', 'api-test-project-001', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status, deleted = 0;

INSERT INTO conversation_rooms (
  id, subject, deleted, "createdUser", "modifiedUser", "roomType", "projectId",
  "createdUserName", "modifiedUserName", "projectShortcode", "dateModified"
) VALUES (
  'api-test-convroom-001', 'API Test Room', 0, 'api-test-user-0001', 'api-test-user-0001',
  'project', 'api-test-project-001', 'API Tester', 'API Tester', 'ATP', NOW() - INTERVAL '1 day'
)
ON CONFLICT (id) DO UPDATE SET deleted = 0, "projectId" = EXCLUDED."projectId";

-- Seed comment for ACL direct-access cases (after conversation room exists)
INSERT INTO comments (
  id, comment, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "relatedTo", "relatedId"
) VALUES (
  'api-test-comment-000001', 'ACL seed comment', 0,
  'api-test-user-0001', 'api-test-user-0001',
  'API Tester', 'API Tester', 'conversationrooms', 'api-test-convroom-001'
)
ON CONFLICT (id) DO UPDATE SET deleted = 0, "relatedId" = EXCLUDED."relatedId";

-- Seed comment on an issue (Mnemosyne reads issue comments only, D-082)
INSERT INTO comments (
  id, comment, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "relatedTo", "relatedId"
) VALUES (
  'api-test-comment-000002', 'Issue seed comment', 0,
  'api-test-user-0001', 'api-test-user-0001',
  'API Tester', 'API Tester', 'issues', 'api-test-issue-000001'
)
ON CONFLICT (id) DO UPDATE SET deleted = 0, "relatedId" = EXCLUDED."relatedId";

-- Conversation room counts: a vote room with known tallies and an empty room in the member's project,
-- and a room in another project for the members scope.
INSERT INTO conversation_rooms (
  id, subject, deleted, "createdUser", "modifiedUser", "roomType", "projectId",
  "createdUserName", "modifiedUserName", "projectShortcode", "dateModified"
) VALUES
  ('api-test-convroom-cnt-vote', 'API Test Vote Room', 0, 'api-test-user-0001', 'api-test-user-0001',
   'vote', 'api-test-project-001', 'API Tester', 'API Tester', 'ATP', NOW()),
  ('api-test-convroom-cnt-empty', 'API Test Empty Room', 0, 'api-test-user-0001', 'api-test-user-0001',
   'project', 'api-test-project-001', 'API Tester', 'API Tester', 'ATP', NOW()),
  ('api-test-convroom-cnt-other', 'API Test Other Project Room', 0, 'api-test-user-0001', 'api-test-user-0001',
   'project', 'api-test-project-002', 'API Tester', 'API Tester', 'P4MM', NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0, "projectId" = EXCLUDED."projectId", "roomType" = EXCLUDED."roomType";

DELETE FROM comments WHERE "relatedId" LIKE 'api-test-convroom-cnt-%';
DELETE FROM votes WHERE "relatedId" LIKE 'api-test-convroom-cnt-%';

-- Vote room: 2 agree, 1 disagree, 1 other comment, plus a deleted (and newer) agree that must not count.
INSERT INTO comments (
  id, comment, deleted, "createdUser", "modifiedUser", "createdUserName", "modifiedUserName",
  "relatedTo", "relatedId", "dateCreated", "dateModified"
) VALUES
  ('api-test-comment-cnt-01', 'I agree', 0, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', '2026-01-01 09:00:00', '2026-01-01 09:00:00'),
  ('api-test-comment-cnt-02', 'I agree', 0, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
  ('api-test-comment-cnt-03', 'I disagree', 0, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', '2026-01-01 11:00:00', '2026-01-01 11:00:00'),
  ('api-test-comment-cnt-04', 'Why not both?', 0, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', '2026-01-02 12:00:00', '2026-01-02 12:00:00'),
  ('api-test-comment-cnt-05', 'I agree', 1, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', '2026-01-03 13:00:00', '2026-01-03 13:00:00'),
  ('api-test-comment-cnt-06', 'Other project', 0, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-other', '2026-01-01 09:00:00', '2026-01-01 09:00:00');

-- Vote room: 2 likes and 1 vote that is not a like.
INSERT INTO votes (
  id, vote, "createdUser", "modifiedUser", "createdUserName", "modifiedUserName",
  "relatedTo", "relatedId", "dateCreated", "dateModified"
) VALUES
  ('api-test-vote-cnt-01', 1, 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', NOW(), NOW()),
  ('api-test-vote-cnt-02', 1, 'api-test-user-acl-mem', 'api-test-user-acl-mem', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', NOW(), NOW()),
  ('api-test-vote-cnt-03', 0, 'api-test-user-acl-np', 'api-test-user-acl-np', 'API Tester', 'API Tester',
   'conversationrooms', 'api-test-convroom-cnt-vote', NOW(), NOW());

-- Docs: one per project so the members scope can be checked; 000003 holds seeded content,
-- 000001 and 000004 have none so the content create cases have a doc to fill.
-- 000005/000006 are owned by the members user (unlocked/locked) for the lock cases;
-- 000007 is locked and holds content 0003, so content writes on it are rejected.
INSERT INTO doc (
  id, "projectId", title, "ownerId", locked, deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-doc-000001', 'api-test-project-001', 'API Tester Doc', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000002', 'api-test-project-002', 'API Tester Other Doc', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000008', 'api-test-project-003', 'API Tester AI Limits Doc', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000003', 'api-test-project-001', 'API Tester Doc With Content', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000004', 'api-test-project-001', 'API Tester Doc For Client Content', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000005', 'api-test-project-001', 'API Tester Members Doc', 'api-test-user-acl-mem', FALSE, FALSE,
   'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000006', 'api-test-project-001', 'API Tester Members Locked Doc', 'api-test-user-acl-mem', TRUE, FALSE,
   'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000009', 'api-test-project-003', 'API Tester Proactive AI Doc', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000007', 'api-test-project-001', 'API Tester Locked Doc', 'api-test-user-0001', TRUE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, locked = EXCLUDED.locked;
-- 000009 (project 003) lets Clio act on its own (Docs AI mode everywhere) for the proactive Docassist cases.
UPDATE doc SET "aiMode" = 'everywhere' WHERE id = 'api-test-doc-000009';

-- Doc content: one row per doc, one in each project so the members scope can be checked
INSERT INTO doccontent (
  id, "docId", "projectId", state, html, "plainText", "byteSize", deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-doccontent-0001', 'api-test-doc-000003', 'api-test-project-001', 'c2VlZA==', '<p>Seed</p>', 'Seed', 8, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doccontent-0002', 'api-test-doc-000002', 'api-test-project-002', 'c2VlZA==', '<p>Seed</p>', 'Seed', 8, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doccontent-0003', 'api-test-doc-000007', 'api-test-project-001', 'c2VlZA==', '<p>Seed</p>', 'Seed', 8, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Doc version states: one per project so the members scope can be checked
INSERT INTO docversionstate (
  id, "docId", "projectId", state, "byteSize", deleted,
  "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docverstate-001', 'api-test-doc-000003', 'api-test-project-001', 'c2VlZA==', 8, FALSE,
   'api-test-user-0001', 'API Tester', NOW()),
  ('api-test-docverstate-002', 'api-test-doc-000002', 'api-test-project-002', 'c2VlZA==', 8, FALSE,
   'api-test-user-0001', 'API Tester', NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Doc versions (Docs D-006): one per project on the seeded states, plus a spare state
-- on the generated-POST doc that no version uses yet.
INSERT INTO docversionstate (
  id, "docId", "projectId", state, "byteSize", deleted,
  "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docverstate-003', 'api-test-doc-000001', 'api-test-project-001', 'c2VlZA==', 8, FALSE,
   'api-test-user-0001', 'API Tester', NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;
DELETE FROM docversion WHERE "stateId" = 'api-test-docverstate-003';
INSERT INTO docversion (
  id, "docId", "projectId", "stateId", kind, "byteSize", "schemaVersion", deleted,
  "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docversion-001', 'api-test-doc-000003', 'api-test-project-001', 'api-test-docverstate-001', 'auto', 8, 1, FALSE,
   'api-test-user-0001', 'API Tester', NOW()),
  ('api-test-docversion-002', 'api-test-doc-000002', 'api-test-project-002', 'api-test-docverstate-002', 'auto', 8, 1, FALSE,
   'api-test-user-0001', 'API Tester', NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Clock state (Schedules D-002): cleared, so the clocktick cases start with no row for a subscriber.
DELETE FROM clock_state;

-- Runtime health (Runtime D-020): cleared, so the runtimehealth cases start with no report.
DELETE FROM runtime_health;

-- Tags (Tags D-001): the same name in each project, so per-project names and the
-- members scope can be checked; one tagging per project on its seeded issue.
INSERT INTO tags (
  id, "projectId", tag, deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-tag-000001', 'api-test-project-001', 'API Tester Tag', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-tag-000002', 'api-test-project-002', 'API Tester Tag', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-tag-000003', 'api-test-project-001', 'api-tester-frontend', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-tag-000004', 'api-test-project-001', 'api-tester-backend', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0, tag = EXCLUDED.tag, "projectId" = EXCLUDED."projectId";

INSERT INTO tagged (id, "tagId", "relatedTo", "relatedId") VALUES
  ('api-test-tagged-00001', 'api-test-tag-000001', 'issue', 'api-test-issue-000001'),
  ('api-test-tagged-00002', 'api-test-tag-000002', 'issue', 'api-test-issue-000003'),
  ('api-test-tagged-00003', 'api-test-tag-000001', 'conversationroom', 'api-test-convroom-001'),
  ('api-test-tagged-00004', 'api-test-tag-000002', 'conversationroom', 'api-test-convroom-cnt-other'),
  -- agaia-4987: issue 1 and room 001 carry two tags, issue 2 and the vote room one, so a tag filter
  -- that matches both tags must still list each record once, counted and paged right.
  ('api-test-tagged-00005', 'api-test-tag-000003', 'issue', 'api-test-issue-000001'),
  ('api-test-tagged-00006', 'api-test-tag-000004', 'issue', 'api-test-issue-000001'),
  ('api-test-tagged-00007', 'api-test-tag-000003', 'issue', 'api-test-issue-000002'),
  ('api-test-tagged-00008', 'api-test-tag-000003', 'conversationroom', 'api-test-convroom-001'),
  ('api-test-tagged-00009', 'api-test-tag-000004', 'conversationroom', 'api-test-convroom-001'),
  ('api-test-tagged-00010', 'api-test-tag-000003', 'conversationroom', 'api-test-convroom-cnt-vote')
ON CONFLICT (id) DO NOTHING;

-- Ideas: one per project so members scope can be checked through the idea's children
INSERT INTO ideas (
  id, "projectId", title, description, status, deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-idea-000001', 'api-test-project-001', 'API Tester Idea', 'Seed idea', 'open', FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-idea-000002', 'api-test-project-002', 'API Tester Other Idea', 'Seed idea outside membership', 'open', FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO idea_messages (
  id, "ideaId", body, kind, deleted, "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-ideamsg-00001', 'api-test-idea-000001', 'Seed message', 'message', FALSE, 'api-test-user-0001', 'API Tester', NOW()),
  ('api-test-ideamsg-00002', 'api-test-idea-000002', 'Seed message', 'message', FALSE, 'api-test-user-0001', 'API Tester', NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Uploads related to each idea (screens). The member's points at a committed PNG so
-- GET /upload/{id} can stream it; the other project's has no file on disk.
INSERT INTO uploads (
  id, name, status, "relatedTo", "relatedId", "fileType", "fileMime", "fileSize", "filePath",
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-upload-idea-01', 'screen-a1.png', 'uploaded', 'idea', 'api-test-idea-000001', 'image/png', 'image/png', '69',
   '/var/www/html/tools/api-tester/fixtures/files/idea-screen.png',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-upload-idea-02', 'screen-b1.png', 'uploaded', 'idea', 'api-test-idea-000002', 'image/png', 'image/png', '0',
   NULL,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-upload-issue-01', 'shot-i1.png', 'uploaded', 'issue', 'api-test-issue-000001', 'image/png', 'image/png', '69',
   '/var/www/html/tools/api-tester/fixtures/files/idea-screen.png',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-upload-issue-02', 'shot-i3.png', 'uploaded', 'issue', 'api-test-issue-000003', 'image/png', 'image/png', '0',
   NULL,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "relatedTo" = EXCLUDED."relatedTo", "relatedId" = EXCLUDED."relatedId",
  "fileSize" = EXCLUDED."fileSize", "filePath" = EXCLUDED."filePath";

INSERT INTO idea_plans (
  id, "ideaId", version, body, status, deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-ideaplan-0001', 'api-test-idea-000001', 1, '{"summary":"Seed plan","issues":[]}', 'proposed', FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-ideaplan-0002', 'api-test-idea-000002', 1, '{"summary":"Seed plan","issues":[]}', 'proposed', FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO idea_plan_issues (
  id, "ideaId", "ideaplanId", key, "issueId", deleted, "dateCreated"
) VALUES
  ('api-test-ideaplanis-01', 'api-test-idea-000001', 'api-test-ideaplan-0001', 'A1', 'api-test-issue-000001', FALSE, NOW()),
  ('api-test-ideaplanis-02', 'api-test-idea-000002', 'api-test-ideaplan-0002', 'B1', 'api-test-issue-000003', FALSE, NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Issue with milestone + one without milestone (NULL/EMPTY query coverage)
INSERT INTO issues (
  id, subject, deleted, "createdUser", owner, assignee, "reportedUser", "modifiedUser",
  priority, status, "projectId", "milestoneId", "typeId", "createdUserName", "modifiedUserName",
  "statusId", "projectShortcode", "isPlanned", "isReopened", "issueNumber"
) VALUES
(
  'api-test-issue-000001', 'API Tester Seed Issue', 0,
  'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001',
  'medium', 'new', 'api-test-project-001', 'api-test-milestone-01', (SELECT bug_type FROM seed_ctx),
  'API Tester', 'API Tester', (SELECT new_status FROM seed_ctx), 'ATP', 0, 0, 1
),
(
  'api-test-issue-000002', 'Backlog Issue No Milestone', 0,
  'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001',
  'low', 'new', 'api-test-project-001', NULL, (SELECT bug_type FROM seed_ctx),
  'API Tester', 'API Tester', (SELECT new_status FROM seed_ctx), 'ATP', 0, 0, 2
),
(
  'api-test-issue-000003', 'Other Project Issue', 0,
  'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001',
  'low', 'new', 'api-test-project-002', NULL, (SELECT bug_type FROM seed_ctx),
  'API Tester', 'API Tester', (SELECT new_status FROM seed_ctx), 'P4MM', 0, 0, 3
)
ON CONFLICT (id) DO UPDATE SET subject = EXCLUDED.subject, deleted = 0, "milestoneId" = EXCLUDED."milestoneId";

INSERT INTO saved_searches (
  id, "createdUser", "createdUserName", public, "relatedTo", name, searchquery, "projectId", deleted
) VALUES (
  'api-test-savedsearch1', 'api-test-user-0001', 'API Tester', 1, 'issue',
  'Open Issues', '(Issue.projectId : api-test-project-001)', 'api-test-project-001', 0
)
ON CONFLICT (id) DO UPDATE SET public = 1, deleted = 0;

INSERT INTO system_notifications (
  id, description, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", context
) VALUES (
  'api-test-sysnotif-01', 'API tester notification', 'api-test-user-0001', 'API Tester',
  'api-test-user-0001', 'API Tester', '{"source":"api-tester"}'
)
ON CONFLICT (id) DO UPDATE SET description = EXCLUDED.description;

INSERT INTO time_logs (
  id, deleted, "createdUser", "modifiedUser", "issueId", minutes, hours, days, context,
  "createdUserName", "modifiedUserName", "projectId", "projectShortcode"
) VALUES (
  'api-test-timelog-00001', 0, 'api-test-user-0001', 'api-test-user-0001',
  'api-test-issue-000001', 30, 0, 0, 'work',
  'API Tester', 'API Tester', 'api-test-project-001', 'ATP'
)
ON CONFLICT (id) DO UPDATE SET minutes = 30, deleted = 0;

INSERT INTO activities (
  id, description, "createdUser", "relatedTo", "relatedId", type, "createdUserName", deleted
) VALUES (
  'api-test-activity-0001', 'Seeded activity', 'api-test-user-0001',
  'Issue', 'api-test-issue-000001', 'create', 'API Tester', 0
)
ON CONFLICT (id) DO UPDATE SET deleted = 0;

INSERT INTO system_notification_recipients (
  id, "systemNotificationId", "userId", "isRead",
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName"
) VALUES (
  'api-test-sysnotifrec01', 'api-test-sysnotif-01', 'api-test-user-0001', 0,
  'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET "isRead" = 0, "userId" = EXCLUDED."userId";

-- Notifications about one entity, for the mark-related-as-read cases (agaia-4065).
-- The aclNoProject user receives no other notifications, so its counts are exact.
INSERT INTO system_notifications (
  id, description, "relatedTo", "relatedId",
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", context
) VALUES
  ('api-test-sysnotif-rel-issue', 'Issue@api-test-issue-000001 updated', 'issue', 'api-test-issue-000001',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', '{"source":"api-tester"}'),
  ('api-test-sysnotif-rel-comment', 'Comment on Issue@api-test-issue-000001', 'issue', 'api-test-issue-000001',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', '{"source":"api-tester"}'),
  ('api-test-sysnotif-rel-timelog', 'Timelog on Issue@api-test-issue-000001', 'issue', 'api-test-issue-000001',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', '{"source":"api-tester"}'),
  ('api-test-sysnotif-rel-other', 'Issue@api-test-issue-000002 updated', 'issue', 'api-test-issue-000002',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', '{"source":"api-tester"}'),
  ('api-test-sysnotif-rel-mstone', 'Milestone with the issue id', 'milestone', 'api-test-issue-000001',
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', '{"source":"api-tester"}')
ON CONFLICT (id) DO UPDATE SET "relatedTo" = EXCLUDED."relatedTo", "relatedId" = EXCLUDED."relatedId";

INSERT INTO system_notification_recipients (
  id, "systemNotificationId", "userId", "isRead",
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName"
) VALUES
  ('api-test-snr-rel-issue-np', 'api-test-sysnotif-rel-issue', 'api-test-user-acl-np', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'),
  ('api-test-snr-rel-issue-mb', 'api-test-sysnotif-rel-issue', 'api-test-user-0002', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'),
  ('api-test-snr-rel-comment-np', 'api-test-sysnotif-rel-comment', 'api-test-user-acl-np', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'),
  ('api-test-snr-rel-timelog-np', 'api-test-sysnotif-rel-timelog', 'api-test-user-acl-np', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'),
  ('api-test-snr-rel-other-np', 'api-test-sysnotif-rel-other', 'api-test-user-acl-np', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester'),
  ('api-test-snr-rel-mstone-np', 'api-test-sysnotif-rel-mstone', 'api-test-user-acl-np', 0,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester')
ON CONFLICT (id) DO UPDATE SET "isRead" = 0, "userId" = EXCLUDED."userId";

INSERT INTO dashboards (
  id, "userId", name, deleted, widgets
) VALUES (
  'api-test-dashboard-001', 'api-test-user-0001', 'API Tester Dashboard', 0, '[]'
)
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, deleted = 0;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-agent-get', 'api-test-role-acl-ns', 'agent.get', 0, NOW(), NOW()),
  ('atp-acl-no-setting-agent-create', 'api-test-role-acl-ns', 'agent.create', 0, NOW(), NOW()),
  ('atp-acl-ns-agentcred-get', 'api-test-role-acl-ns', 'agentcredential.get', 0, NOW(), NOW()),
  -- credential grants without agent.update: issuing or revoking still needs update access to the agent
  ('atp-acl-ns-agent-update', 'api-test-role-acl-ns', 'agent.update', 0, NOW(), NOW()),
  ('atp-acl-ns-agentcred-create', 'api-test-role-acl-ns', 'agentcredential.create', 1, NOW(), NOW()),
  ('atp-acl-ns-agentcred-delete', 'api-test-role-acl-ns', 'agentcredential.delete', 1, NOW(), NOW()),
  -- service clients are administered by admins only
  ('atp-acl-ns-serviceclient-get', 'api-test-role-acl-ns', 'serviceclient.get', 0, NOW(), NOW()),
  ('atp-acl-ns-serviceclient-update', 'api-test-role-acl-ns', 'serviceclient.update', 0, NOW(), NOW()),
  -- jobs and their attempts are system work, for admins only (Runtime D-008)
  ('atp-acl-ns-job-get', 'api-test-role-acl-ns', 'job.get', 0, NOW(), NOW()),
  ('atp-acl-ns-job-update', 'api-test-role-acl-ns', 'job.update', 0, NOW(), NOW()),
  ('atp-acl-ns-jobattempt-get', 'api-test-role-acl-ns', 'jobattempt.get', 0, NOW(), NOW()),
  -- capacity calibrations benchmark the installation, for admins only (Runtime D-016)
  ('atp-acl-ns-capcal-get', 'api-test-role-acl-ns', 'capacitycalibration.get', 0, NOW(), NOW()),
  ('atp-acl-ns-capcal-create', 'api-test-role-acl-ns', 'capacitycalibration.create', 0, NOW(), NOW()),
  -- service enrollment requests are listed and decided by admins only (D-066)
  ('atp-acl-ns-serviceenrollment-get', 'api-test-role-acl-ns', 'serviceenrollment.get', 0, NOW(), NOW()),
  ('atp-acl-ns-serviceenrollment-update', 'api-test-role-acl-ns', 'serviceenrollment.update', 0, NOW(), NOW()),
  -- enrollment tokens are issued and listed by admins only (D-070)
  ('atp-acl-ns-setoken-get', 'api-test-role-acl-ns', 'serviceenrollmenttoken.get', 0, NOW(), NOW()),
  ('atp-acl-ns-setoken-create', 'api-test-role-acl-ns', 'serviceenrollmenttoken.create', 0, NOW(), NOW());

-- Profile aclAgent (gaia-dev scaffold api-cases --new-profile)
INSERT INTO users (
  id, password, email, name, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "accountStatus", "failedLoginAttempts"
) VALUES (
  'api-test-user-acl-agent',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-acl-agent@example.com',
  'API Tester ACL Agent',
  0,
  'api-test-user-0001', 'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
)
ON CONFLICT (id) DO UPDATE SET email = EXCLUDED.email, deleted = 0;

INSERT INTO roles (
  id, name, description, deleted, "createdUser", "modifiedUser", "createdUserName", "modifiedUserName"
) VALUES (
  'api-test-role-acl-agent', 'ACL Agent', 'ACL Agent', 0,
  'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, deleted = 0;

INSERT INTO user_roles (
  id, "createdUser", "modifiedUser", "userId", "roleId",
  "createdUserName", "modifiedUserName"
) VALUES (
  'api-test-userrole-acl-agent', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-acl-agent', 'api-test-role-acl-agent', 'API Tester', 'API Tester'
)
ON CONFLICT (id) DO UPDATE SET "userId" = EXCLUDED."userId", "roleId" = EXCLUDED."roleId";

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-acl-agent-agent-get', 'api-test-role-acl-agent', 'agent.get', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-agent-create', 'api-test-role-acl-agent', 'agent.create', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-agent-update', 'api-test-role-acl-agent', 'agent.update', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-agent-delete', 'api-test-role-acl-agent', 'agent.delete', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-userrole-get', 'api-test-role-acl-agent', 'userrole.get', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-userrole-create', 'api-test-role-acl-agent', 'userrole.create', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-userrole-update', 'api-test-role-acl-agent', 'userrole.update', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-userrole-delete', 'api-test-role-acl-agent', 'userrole.delete', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-permission-get', 'api-test-role-acl-agent', 'permission.get', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-permission-create', 'api-test-role-acl-agent', 'permission.create', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-permission-update', 'api-test-role-acl-agent', 'permission.update', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-permission-delete', 'api-test-role-acl-agent', 'permission.delete', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-user-get', 'api-test-role-acl-agent', 'user.get', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-user-create', 'api-test-role-acl-agent', 'user.create', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-user-update', 'api-test-role-acl-agent', 'user.update', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-user-delete', 'api-test-role-acl-agent', 'user.delete', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-role-get', 'api-test-role-acl-agent', 'role.get', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-role-create', 'api-test-role-acl-agent', 'role.create', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-role-update', 'api-test-role-acl-agent', 'role.update', 1, NOW(), NOW()),
  ('atp-acl-acl-agent-role-delete', 'api-test-role-acl-agent', 'role.delete', 1, NOW(), NOW()),
  -- agentcredential.create is denied: issuing credentials is granted apart from editing agents
  ('atp-acl-agent-agentcred-create', 'api-test-role-acl-agent', 'agentcredential.create', 0, NOW(), NOW()),
  ('atp-acl-agent-agentcred-get', 'api-test-role-acl-agent', 'agentcredential.get', 1, NOW(), NOW()),
  ('atp-acl-agent-agentcred-delete', 'api-test-role-acl-agent', 'agentcredential.delete', 1, NOW(), NOW()),
  -- agenttool.*: the ACL allows tool grants, so only AgentEscalationGuard stops an agent granting itself tools
  ('atp-acl-agent-agenttool-get', 'api-test-role-acl-agent', 'agenttool.get', 1, NOW(), NOW()),
  ('atp-acl-agent-agenttool-create', 'api-test-role-acl-agent', 'agenttool.create', 1, NOW(), NOW()),
  ('atp-acl-agent-agenttool-update', 'api-test-role-acl-agent', 'agenttool.update', 1, NOW(), NOW()),
  ('atp-acl-agent-agenttool-delete', 'api-test-role-acl-agent', 'agenttool.delete', 1, NOW(), NOW()),
  -- agentspec.get without agent.* rights beyond get: a runtime reads specs through its own grant
  ('atp-acl-agent-agentspec-get', 'api-test-role-acl-agent', 'agentspec.get', 1, NOW(), NOW());

-- Agent: a second agent user (no sponsor, no role), a target the aclAgent profile may change
INSERT INTO users (
  id, password, email, name, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "accountStatus", "failedLoginAttempts"
) VALUES (
  'api-test-user-agent2',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-agent2@example.com',
  'API Tester Other Agent',
  0,
  'api-test-user-0001', 'api-test-user-0001',
  'API Tester',
  'API Tester',
  'active',
  0
)
ON CONFLICT (id) DO UPDATE SET email = EXCLUDED.email, deleted = 0;

-- Agent: a third agent user whose account is disabled (delegable on paper, hidden from runtimes)
INSERT INTO users (
  id, password, email, name, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "accountStatus", "failedLoginAttempts"
) VALUES (
  'api-test-user-agent3',
  '$2y$10$OH8mqmGV2uLOLyoSdLGm/ejzhLXVOsOz/Ld2fi610E/qWWTqQ6e1G',
  'api-tester-agent3@example.com',
  'API Tester Inactive Agent',
  0,
  'api-test-user-0001', 'api-test-user-0001',
  'API Tester',
  'API Tester',
  'disabled',
  0
)
ON CONFLICT (id) DO UPDATE SET email = EXCLUDED.email, "accountStatus" = 'disabled', deleted = 0;

-- Agent: the aclAgent profile's user and the second user are agents (users.type plus an agents row)
UPDATE users SET type = 'agent' WHERE id IN ('api-test-user-acl-agent', 'api-test-user-agent2', 'api-test-user-agent3');

INSERT INTO agents (
  id, "userId", "name", "purpose", "sponsorId", "rolePrompt", "modelConfig", "maxTurns", "maxRunsPerIssue", "permissionMode", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-agent-000001', 'api-test-user-acl-agent', 'API Tester ACL Agent', 'Seed agent that signs in', 'api-test-user-0001', 'You are a test agent.', '{"simple":"sonnet","complex":"opus","escalation":"opus"}', 40, 10, 'acceptEdits', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-agent-000002', 'api-test-user-agent2', 'API Tester Other Agent', 'Seed agent without a sponsor', NULL, NULL, NULL, NULL, NULL, NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-agent-000003', 'api-test-user-agent3', 'API Tester Inactive Agent', 'Seed agent with a disabled user', NULL, NULL, NULL, NULL, NULL, NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "userId" = EXCLUDED."userId", name = EXCLUDED.name, "sponsorId" = EXCLUDED."sponsorId", deleted = FALSE;

-- Runtime reads (D-068): only the second agent is delegable (agent 1 has no scopes, agent 3's user is disabled)
UPDATE agents SET "delegationScopes" = '["issue.*"]' WHERE id IN ('api-test-agent-000002', 'api-test-agent-000003');

-- Agentcredential: the aclAgent profile signs in with client_credentials (agents cannot use the
-- password grant). Its client holds the bcrypt hash of the profile's clientSecret.
INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id, kind)
VALUES (
  'api-test-oauth-client-acl-agent', 'agent-api-tester-acl-agent',
  '$2y$10$S55LDcjkRWihbnLkitDlFudFbf7VglJUgkdwvXuOpOQsqi7OL.Y.2',
  '', 'client_credentials', NULL, 'api-test-user-acl-agent', 'agent'
)
ON CONFLICT (client_id) DO UPDATE SET
  client_secret = EXCLUDED.client_secret,
  grant_types = EXCLUDED.grant_types,
  user_id = EXCLUDED.user_id,
  kind = EXCLUDED.kind;

INSERT INTO agentcredentials (
  id, "agentId", "clientId", "lastUsedAt", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-agentcredential-000001', 'api-test-agent-000001', 'agent-api-tester-acl-agent', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "agentId" = EXCLUDED."agentId", "clientId" = EXCLUDED."clientId", deleted = FALSE;

-- Serviceclient: a runtime service client (no user). Its oauth client holds the bcrypt hash of the
-- serviceRuntime profile's clientSecret; client cases show its token is refused on CRUD resources.
INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id, kind)
VALUES (
  'api-test-oauth-client-service', 'service-api-tester-runtime',
  '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu',
  '', 'client_credentials', NULL, NULL, 'service'
)
ON CONFLICT (client_id) DO UPDATE SET
  client_secret = EXCLUDED.client_secret,
  grant_types = EXCLUDED.grant_types,
  user_id = NULL,
  kind = EXCLUDED.kind,
  previous_client_secret = NULL,
  previous_secret_expires = NULL;

-- An unbound runtime (D-074): same secret and read scopes as the runtime above, bound to no workspace.
INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id, kind)
VALUES (
  'api-test-oauth-client-unbound', 'service-api-tester-unbound',
  '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu',
  '', 'client_credentials', NULL, NULL, 'service'
)
ON CONFLICT (client_id) DO UPDATE SET
  client_secret = EXCLUDED.client_secret,
  grant_types = EXCLUDED.grant_types,
  user_id = NULL,
  kind = EXCLUDED.kind,
  previous_client_secret = NULL,
  previous_secret_expires = NULL;

INSERT INTO serviceclients (
  id, name, kind, status, scopes, "clientId", "lastUsedAt", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-serviceclient-000005', 'API Tester Unbound Runtime', 'runtime', 'active', '["agent.get","agentspec.get","agenttool.get","agentskill.get","skill.get","workspace.get","repository.get"]', 'service-api-tester-unbound', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, kind = EXCLUDED.kind, status = 'active', scopes = EXCLUDED.scopes, "clientId" = EXCLUDED."clientId", deleted = FALSE;

INSERT INTO serviceclients (
  id, name, kind, status, scopes, "clientId", "lastUsedAt", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-serviceclient-000001', 'API Tester Runtime', 'runtime', 'active', '["agent.delegate","agent.read","project.read","issue.read","agent.get","agentspec.get","agenttool.get","agentskill.get","skill.get","workspace.get","repository.get","agentblock.get","agentblock.create","agentblock.update","agentevent.get","agentevent.create","runtimehealth.create","runtimehealth.get","serviceclient.rotate"]', 'service-api-tester-runtime', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, kind = EXCLUDED.kind, status = 'active', scopes = EXCLUDED.scopes, "clientId" = EXCLUDED."clientId", deleted = FALSE;

-- Token introspection (D-065): the serviceHermes profile signs in as a hermes service client with the
-- token.introspect scope, and a second runtime client (no case disables it) holds a delegated and a
-- service token. Fixed tokens of each actor type are seeded so client cases can introspect them.
-- The serviceAres profile signs in as an ares service client, which stores embeddings (D-072).
-- These clients have the serviceRuntime profile's secret.
INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id, kind)
VALUES
  ('api-test-oauth-client-hermes', 'service-api-tester-hermes',
   '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu', '', 'client_credentials', NULL, NULL, 'service'),
  ('api-test-oauth-client-delegator', 'service-api-tester-delegator',
   '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu', '', 'client_credentials', NULL, NULL, 'service'),
  ('api-test-oauth-client-ares', 'service-api-tester-ares',
   '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu', '', 'client_credentials', NULL, NULL, 'service'),
  ('api-test-oauth-client-mnemosyne', 'service-api-tester-mnemosyne',
   '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu', '', 'client_credentials', NULL, NULL, 'service'),
  ('api-test-oauth-client-observability', 'service-api-tester-observability',
   '$2y$10$W3vHdhjl0OjQmePY7V9.4OJ9Z2zrGUGSEE5.GoKvYHsbjxann90Fu', '', 'client_credentials', NULL, NULL, 'service')
ON CONFLICT (client_id) DO UPDATE SET
  client_secret = EXCLUDED.client_secret,
  grant_types = EXCLUDED.grant_types,
  user_id = NULL,
  kind = EXCLUDED.kind,
  previous_client_secret = NULL,
  previous_secret_expires = NULL;

INSERT INTO serviceclients (
  id, name, kind, status, scopes, "clientId", "lastUsedAt", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-serviceclient-000002', 'API Tester Hermes', 'hermes', 'active', '["token.introspect","clocktick.create"]', 'service-api-tester-hermes', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-serviceclient-000003', 'API Tester Delegator', 'runtime', 'active', '["agent.delegate","agent.read"]', 'service-api-tester-delegator', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-serviceclient-000004', 'API Tester Ares', 'ares', 'active', '["issue.get","issue.update","searchpending.get","serviceclient.rotate","agent.delegate","agent.get","doc.get","docaioptout.get","projectai.get"]', 'service-api-tester-ares', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-serviceclient-000007', 'API Tester Mnemosyne', 'mnemosyne', 'active', '["token.introspect","repository.get","workspace.get","project.get","issue.get","comment.get","doc.get","doccontent.get","projectai.get","serviceclient.rotate"]', 'service-api-tester-mnemosyne', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-serviceclient-000008', 'API Tester Observability', 'observability', 'active', '["runtimeoverdue.get","runtimelane.get","agentblock.get","agentevent.get","runtimehealth.get","serviceclient.rotate"]', 'service-api-tester-observability', NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, kind = EXCLUDED.kind, status = 'active', scopes = EXCLUDED.scopes, "clientId" = EXCLUDED."clientId", deleted = FALSE;

-- A worker that stopped sending heartbeats long ago: one overdue row (worker.heartbeat) for the Runtimeoverdue cases.
INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt", "stoppedAt")
VALUES ('api-test-worker-overdue', 'api-tester', 1, 'default', '2020-01-01 00:00:00', '2020-01-01 00:00:00', NULL)
ON CONFLICT (id) DO UPDATE SET "lastSeenAt" = EXCLUDED."lastSeenAt", "stoppedAt" = NULL;

-- A live worker (heartbeat far ahead), so the capacity check at publish (PP-018 §6.3) has capacity to judge against:
-- with no live worker and no calibration a lane has no capacity and every publish exceeds. Not on the external lane,
-- which CapacityCalibrationTest needs without a worker.
INSERT INTO workers (id, host, pid, lanes, "startedAt", "lastSeenAt", "stoppedAt")
VALUES ('api-test-worker-live', 'api-tester', 2, 'dispatcher,internal,agent,bulk', '2020-01-01 00:00:00', '2100-01-01 00:00:00', NULL)
ON CONFLICT (id) DO UPDATE SET lanes = EXCLUDED.lanes, "lastSeenAt" = EXCLUDED."lastSeenAt", "stoppedAt" = NULL;

INSERT INTO oauth_access_tokens (access_token, client_id, user_id, expires, scope)
VALUES
  ('api-test-introspect-user', 'projects4me', 'api-tester@example.com', NOW() + INTERVAL '10 years', 'application'),
  ('api-test-introspect-agent', 'agent-api-tester-acl-agent', 'api-tester-acl-agent@example.com', NOW() + INTERVAL '10 years', NULL),
  ('api-test-introspect-delegated', 'service-api-tester-delegator', 'api-tester-acl-agent@example.com', NOW() + INTERVAL '10 years', 'issue.get'),
  ('api-test-introspect-service', 'service-api-tester-delegator', NULL, NOW() + INTERVAL '10 years', 'agent.delegate agent.read'),
  ('api-test-introspect-expired', 'projects4me', 'api-tester@example.com', NOW() - INTERVAL '1 day', 'application')
ON CONFLICT (access_token) DO UPDATE SET
  client_id = EXCLUDED.client_id,
  user_id = EXCLUDED.user_id,
  expires = EXCLUDED.expires,
  scope = EXCLUDED.scope;

-- Serviceenrollment (D-066): requests from earlier runs are removed, so the per-address limit starts
-- afresh. The seeded request is pending but already past its expiry; its poll token is
-- api-tester-expired-poll-token (stored as its SHA-256).
DELETE FROM serviceenrollments;
INSERT INTO serviceenrollments (
  id, name, kind, status, "userCode", "pollTokenHash", "expiresAt", "approvedBy", "serviceclientId", "requesterIp",
  deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-serviceenrollment-000001', 'API Tester Expired Request', 'runtime', 'pending', 'EXP-1RD',
   encode(sha256('api-tester-expired-poll-token'::bytea), 'hex'), (NOW() AT TIME ZONE 'UTC') - INTERVAL '1 hour',
   NULL, NULL, '192.0.2.1', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester',
   (NOW() AT TIME ZONE 'UTC') - INTERVAL '2 hours', (NOW() AT TIME ZONE 'UTC') - INTERVAL '2 hours');

-- Scoped token (D-064): the aclScopedToken profile signs in as the aclAgent user through a client whose
-- scope narrows its tokens to issue.get, project.get and role.get (role.* stays a hard exclusion).
-- Same secret as the aclAgent client.
INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id, kind)
VALUES (
  'api-test-oauth-client-scoped', 'agent-api-tester-scoped',
  '$2y$10$S55LDcjkRWihbnLkitDlFudFbf7VglJUgkdwvXuOpOQsqi7OL.Y.2',
  '', 'client_credentials', 'issue.get project.get role.get', 'api-test-user-acl-agent', 'agent'
)
ON CONFLICT (client_id) DO UPDATE SET
  client_secret = EXCLUDED.client_secret,
  grant_types = EXCLUDED.grant_types,
  scope = EXCLUDED.scope,
  user_id = EXCLUDED.user_id,
  kind = EXCLUDED.kind;

-- Toolserver: seed records (gaia-dev scaffold resource)
INSERT INTO tool_servers (
  id, "name", "kind", "location", "transport", "endpoint", "command", "spec", "description", "schemaRefreshedAt", "refreshError", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-toolserver-000001', 'API Test MCP', 'mcp', 'external', 'http', 'http://127.0.0.1:9/mcp', NULL, NULL, 'Seeded MCP server for the api-tester', NULL, NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-toolserver-get', 'api-test-role-acl-ns', 'toolserver.get', 0, NOW(), NOW()),
  -- a refresh is a PATCH, so it needs toolserver.update
  ('atp-acl-no-setting-toolserver-update', 'api-test-role-acl-ns', 'toolserver.update', 0, NOW(), NOW());

-- Tool: seed records (gaia-dev scaffold resource)
INSERT INTO tools (
  id, "toolServerId", "name", "description", "inputSchema", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-tool-000001', 'api-test-toolserver-000001', 'seed_tool', 'Seeded tool', '{"type":"object","properties":{}}', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-tool-get', 'api-test-role-acl-ns', 'tool.get', 0, NOW(), NOW());

-- Agenttool: seed records (gaia-dev scaffold resource)
INSERT INTO agent_tools (
  id, "agentId", "toolServerId", "toolId", "permissionRule", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-agenttool-000001', 'api-test-agent-000001', 'api-test-toolserver-000001', NULL, NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-agenttool-get', 'api-test-role-acl-ns', 'agenttool.get', 0, NOW(), NOW()),
  ('atp-acl-no-setting-agentspec-get', 'api-test-role-acl-ns', 'agentspec.get', 0, NOW(), NOW()),
  ('atp-acl-no-setting-workflowevent-get', 'api-test-role-acl-ns', 'workflowevent.get', 0, NOW(), NOW()),
  ('atp-acl-ns-integrationconnector-get', 'api-test-role-acl-ns', 'integrationconnector.get', 0, NOW(), NOW()),
  ('atp-acl-ns-issuepriority-get', 'api-test-role-acl-ns', 'issuepriority.get', 0, NOW(), NOW()),
  ('atp-acl-no-setting-bulk-create', 'api-test-role-acl-ns', 'bulk.create', 0, NOW(), NOW());
-- Useridentity: seed records (gaia-dev scaffold resource)
INSERT INTO user_identities (
  id, "userId", "provider", "handle", "email", "publicKeyFingerprint", "verified", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-useridentity-000001', 'api-test-user-acl-agent', 'github', 'api-tester-agent', 'agent@example.com', NULL, TRUE, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  -- a second user shares the same provider and handle: provider + handle is not unique across users
  ('api-test-useridentity-000002', 'api-test-user-agent2', 'github', 'api-tester-agent', NULL, 'SHA256:apitesterfingerprint', FALSE, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "userId" = EXCLUDED."userId", provider = EXCLUDED.provider, handle = EXCLUDED.handle, deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-useridentity-get', 'api-test-role-acl-ns', 'useridentity.get', 0, NOW(), NOW());

-- Skill: seed records (gaia-dev scaffold resource)
INSERT INTO skills (
  id, "name", "description", "content", "version", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-skill-000001', 'api-test-skill', 'Seed skill trigger text', '# Seed skill', '1.0', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Agentskill: seed records (gaia-dev scaffold resource)
INSERT INTO agent_skills (
  id, "agentId", "skillId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-agentskill-000001', 'api-test-agent-000001', 'api-test-skill-000001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Workspaces D-007: the seeded tool server, skill and second agent sit in the seed workspace; a second
-- workspace holds a tool server (with a tool) and a skill the second agent may not be granted
INSERT INTO workspaces (
  id, "name", "description", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workspace-000002', 'Other workspace', 'Holds the tools and skills of another workspace', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

UPDATE agents SET "workspaceId" = 'api-test-workspace-000001' WHERE id = 'api-test-agent-000002';
UPDATE tool_servers SET "workspaceId" = 'api-test-workspace-000001' WHERE id = 'api-test-toolserver-000001';
UPDATE skills SET "workspaceId" = 'api-test-workspace-000001' WHERE id = 'api-test-skill-000001';

INSERT INTO tool_servers (
  id, "workspaceId", "name", "kind", "location", "transport", "endpoint", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-toolserver-000002', 'api-test-workspace-000002', 'API Test Other MCP', 'mcp', 'external', 'http', 'http://127.0.0.1:9/mcp', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "workspaceId" = EXCLUDED."workspaceId", deleted = FALSE;

INSERT INTO tools (
  id, "toolServerId", "name", "description", "inputSchema", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-tool-000002', 'api-test-toolserver-000002', 'other_tool', 'Tool of the other workspace', '{"type":"object","properties":{}}', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO skills (
  id, "workspaceId", "name", "description", "content", "version", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-skill-000002', 'api-test-workspace-000002', 'api-test-other-skill', 'Skill of the other workspace', '# Other skill', '1.0', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "workspaceId" = EXCLUDED."workspaceId", deleted = FALSE;

-- Workflow: seed records (gaia-dev scaffold resource)
INSERT INTO workflows (
  id, "name", "description", "status", "scope", "version", "ownerId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workflow-000001', 'API Test Workflow', 'Seeded draft workflow', 'Draft', '["api-test-project-001"]', 0, 'api-test-user-0001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-members-workflow-get', 'api-test-role-acl-mem', 'workflow.get', 0, NOW(), NOW()),
  -- Workflows D-001: publishing a version needs workflow.update (permission map).
  ('atp-acl-members-workflow-update', 'api-test-role-acl-mem', 'workflow.update', 0, NOW(), NOW());

-- Workflownode: seed records (gaia-dev scaffold resource)
INSERT INTO workflow_nodes (
  id, "workflowId", "category", "kind", "config", "name", "positionX", "positionY", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workflownode-000001', 'api-test-workflow-000001', 'trigger', 'issue.created', '{}', 'Seed trigger', 0, 0, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-workflownode-000002', 'api-test-workflow-000001', 'actor', 'run_agent', '{"agentId":"api-test-agent-000001"}', 'Seed run agent', 200, 0, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-members-workflownode-get', 'api-test-role-acl-mem', 'workflownode.get', 0, NOW(), NOW());

-- Workflowedge: seed records (gaia-dev scaffold resource)
INSERT INTO workflow_edges (
  id, "workflowId", "fromNodeId", "fromPort", "toNodeId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowedge-000001', 'api-test-workflow-000001', 'api-test-workflownode-000001', 'next', 'api-test-workflownode-000002', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-members-workflowedge-get', 'api-test-role-acl-mem', 'workflowedge.get', 0, NOW(), NOW()),
  ('atp-acl-mem-workflowreference-get', 'api-test-role-acl-mem', 'workflowreference.get', 0, NOW(), NOW());

-- Workflowreference: seed records (gaia-dev scaffold resource)
INSERT INTO workflow_references (
  id, "workflowId", "nodeId", "entityType", "entityId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowreference-000001', 'api-test-workflow-000001', 'api-test-workflownode-000002', 'Agent', 'api-test-agent-000001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Workflowactorstep: a 'Run agent' step waiting for api-test-user-0001's runtime, and
-- one waiting for another user. Each run resets them to pending, since the cases claim
-- and report the first.
INSERT INTO workflow_actor_steps (
  id, "runId", "workflowId", "nodeId", kind, "actorUserId", "agentId", status, prompt, session,
  "claimBy", "finishBy", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowactorstep-000001', 'api-test-workflowrun-000001', 'api-test-workflow-000001',
   'api-test-workflownode-000002', 'run_agent', 'api-test-user-0001', 'api-test-agent-000001', 'pending',
   'Seed prompt', 'new', NOW() + INTERVAL '10 years', NOW() + INTERVAL '10 years', FALSE, NOW(), NOW()),
  ('api-test-workflowactorstep-000002', 'api-test-workflowrun-000001', 'api-test-workflow-000001',
   'api-test-workflownode-000002', 'run_agent', 'api-test-user-0002', 'api-test-agent-000001', 'pending',
   'Seed prompt', 'new', NOW() + INTERVAL '10 years', NOW() + INTERVAL '10 years', FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = 'pending', outcome = NULL, comment = NULL,
  "claimedAt" = NULL, "finishedAt" = NULL;

-- Workflowactorstep: two 'User task' steps on the backlog issue, both assigned to api-test-user-0002. The
-- first is assigned by the Admin role ('1'), which api-test-user-0001 holds in api-test-project-001, so that
-- user completes it as a member of the role; the second has no role, so api-test-user-0001 is refused.
INSERT INTO workflow_actor_steps (
  id, "runId", "workflowId", "nodeId", kind, "actorUserId", "assigneeRole", "projectId", "entityType", "entityId",
  status, prompt, form, deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowactorstep-000003', 'api-test-workflowrun-000001', 'api-test-workflow-000001',
   'api-test-workflownode-000002', 'user_task', 'api-test-user-0002', '1', 'api-test-project-001', 'issue',
   'api-test-issue-000002', 'pending', 'Describe the issue', '[{"field":"description","required":true}]',
   FALSE, NOW(), NOW()),
  ('api-test-workflowactorstep-000004', 'api-test-workflowrun-000001', 'api-test-workflow-000001',
   'api-test-workflownode-000002', 'user_task', 'api-test-user-0002', NULL, 'api-test-project-001', 'issue',
   'api-test-issue-000002', 'pending', 'Describe the issue', '[{"field":"description","required":true}]',
   FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = 'pending', outcome = NULL, comment = NULL,
  "claimedAt" = NULL, "finishedAt" = NULL, "actorUserId" = EXCLUDED."actorUserId",
  "assigneeRole" = EXCLUDED."assigneeRole", prompt = EXCLUDED.prompt, form = EXCLUDED.form;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-mem-workflowactorstep-get', 'api-test-role-acl-mem', 'workflowactorstep.get', 0, NOW(), NOW());

-- Workflowrun and Workflowrunstep: one run with a step in the member's project, one in another project.
-- The runs carry the entity they were for, so the list filters have something to find.
INSERT INTO workflow_runs (
  id, "workflowId", "workflowVersion", "triggerNodeId", "eventName", "eventId", "entityType", "entityId",
  "projectId", depth, status, inputs, "startedAt", "finishedAt", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowrun-000001', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-000001', 'issue', 'api-test-issue-000001', 'api-test-project-001', 0, 'completed', '{}',
   NOW(), NOW(), FALSE, NOW(), NOW()),
  ('api-test-workflowrun-000002', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-000002', 'issue', 'api-test-issue-000003', 'api-test-project-002', 0, 'completed', '{}',
   NOW(), NOW(), FALSE, NOW(), NOW()),
  -- A run still waiting in project 002, so moving that project to a workspace is refused (Workspaces D-009)
  ('api-test-workflowrun-000003', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-000003', 'issue', 'api-test-issue-move-000001', 'api-test-project-002', 0, 'waiting', '{}',
   NOW(), NULL, FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, "entityType" = EXCLUDED."entityType",
  "entityId" = EXCLUDED."entityId", "projectId" = EXCLUDED."projectId", status = EXCLUDED.status;

INSERT INTO workflow_run_steps (
  id, "runId", sequence, "nodeId", category, kind, status, port, inputs, outputs, "startedAt", "finishedAt",
  "durationMs", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowrunstep-000001', 'api-test-workflowrun-000001', 1, 'api-test-workflownode-000001', 'trigger',
   'issue.created', 'completed', 'next', '{}', '{}', NOW(), NOW(), 0, FALSE, NOW(), NOW()),
  ('api-test-workflowrunstep-000002', 'api-test-workflowrun-000002', 1, 'api-test-workflownode-000001', 'trigger',
   'issue.created', 'completed', 'next', '{}', '{}', NOW(), NOW(), 0, FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Runtoken (Workflows D-005): the token of each of those runs, done as the runs completed.
INSERT INTO run_tokens (
  id, "runId", "nodeId", status, "parentTokenId", "joinNodeId", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-runtoken-000001', 'api-test-workflowrun-000001', 'api-test-workflownode-000001', 'done', NULL, NULL,
   FALSE, NOW(), NOW()),
  ('api-test-runtoken-000002', 'api-test-workflowrun-000002', 'api-test-workflownode-000001', 'done', NULL, NULL,
   FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Jobs (Runtime D-008) on the bulk lane, which no test worker drains: a dead job to replay (its payload and error
-- carry secrets to mask), a queued and a succeeded one, and a run outside any project (so no project or workspace
-- counts it) that is running with a queued step job, to cancel. Each seed puts them back as they were.
INSERT INTO workflow_runs (
  id, "workflowId", "workflowVersion", "triggerNodeId", "eventName", "eventId", "entityType", "entityId",
  "projectId", depth, status, inputs, "startedAt", "finishedAt", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-workflowrun-000004', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-000004', 'issue', 'api-test-issue-cancel-000001', NULL, 0, 'running', '{}',
   NOW(), NULL, FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = EXCLUDED.status, "finishedAt" = NULL;

INSERT INTO jobs (
  id, lane, kind, priority, status, "dueAt", attempts, "maxAttempts", "idempotencyKey", "runId", payload,
  "lastError", "createdAt", "finishedAt", "leaseOwner", "leaseExpiresAt", "cancelRequestedAt"
) VALUES
  ('api-test-job-000001', 'bulk', 'api.test', 100, 'dead', NOW(), 2, 2, 'api-test-job:dead', NULL,
   '{"issueId":"api-test-issue-000001","apiKey":"sk-api-test-secret","auth":{"token":"tok-api-test"}}',
   'RuntimeException: call failed with token=tok-api-test', NOW(), NOW(), 'api-test-worker', NULL, NULL),
  ('api-test-job-000002', 'bulk', 'api.test', 100, 'queued', NOW() + INTERVAL '1 day', 0, 8, 'api-test-job:queued',
   NULL, '{}', NULL, NOW(), NULL, NULL, NULL, NULL),
  ('api-test-job-000003', 'bulk', 'api.test', 100, 'succeeded', NOW(), 1, 8, 'api-test-job:succeeded', NULL, '{}',
   NULL, NOW(), NOW(), 'api-test-worker', NULL, NULL),
  ('api-test-job-000004', 'bulk', 'workflow.step', 100, 'queued', NOW() + INTERVAL '1 day', 0, 8,
   'api-test-workflowrun-000004:2', 'api-test-workflowrun-000004',
   '{"runId":"api-test-workflowrun-000004","nodeId":"api-test-workflownode-000001","sequence":2}', NULL, NOW(),
   NULL, NULL, NULL, NULL)
ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status, "dueAt" = EXCLUDED."dueAt", attempts = EXCLUDED.attempts,
  "finishedAt" = EXCLUDED."finishedAt", "leaseOwner" = EXCLUDED."leaseOwner", "leaseExpiresAt" = NULL,
  "cancelRequestedAt" = NULL;

INSERT INTO job_attempts (id, "jobId", attempt, outcome, "errorClass", error, "durationMs", "startedAt") VALUES
  ('api-test-jobattempt-000001', 'api-test-job-000001', 1, 'failed', 'retryable',
   'RuntimeException: call failed with token=tok-api-test', 12, NOW()),
  ('api-test-jobattempt-000002', 'api-test-job-000001', 2, 'failed', 'retryable',
   'RuntimeException: call failed with token=tok-api-test', 15, NOW())
ON CONFLICT (id) DO NOTHING;

-- Integrations D-006: a connection of workspace 1 (fake connector, no credentials) and one failed delivery of it, read
-- by workspace admins only (the no-setting role may not update workspaces).
INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, credentials, config,
  status, "failureStreak", "ownerId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName",
  "dateCreated", "dateModified") VALUES
  ('api-test-intconn-000001', 'api-test-workspace-000001', 'fake', '1', 'API Test Fake', '{}',
   '{"baseUrl":"https://fake.example.com"}', 'needs_attention', 1, 'api-test-user-0001', FALSE, 'api-test-user-0001',
   'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Integrations D-009: two connections the circuit breaker disabled (reason circuit); only the second has a test that
-- passed since, so only it may be set active. Both are reset on every prepare.
INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, credentials, config,
  status, "failureStreak", "circuitState", "circuitOpenings", "disabledReason", "disabledAt", "ownerId", deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified") VALUES
  ('api-test-intconn-000002', 'api-test-workspace-000001', 'fake', '1', 'API Test Disabled Untested', '{}',
   '{"baseUrl":"https://fake.example.com"}', 'disabled', 40, 'open', 3, 'circuit', NOW() - INTERVAL '1 hour',
   'api-test-user-0001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-intconn-000003', 'api-test-workspace-000001', 'fake', '1', 'API Test Disabled Tested', '{}',
   '{"baseUrl":"https://fake.example.com"}', 'disabled', 40, 'open', 3, 'circuit', NOW() - INTERVAL '1 hour',
   'api-test-user-0001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = 'disabled', "failureStreak" = 40, "circuitState" = 'open',
  "circuitOpenings" = 3, "disabledReason" = 'circuit', "disabledAt" = NOW() - INTERVAL '1 hour';

-- Integrations D-016: a webhook registered on the remote of connection 1, which only a workspace admin may delete.
-- The client cases read it, fail it with a hook-secret reset and delete it (D-017: it becomes removing), since the
-- GitHub connector cannot register webhooks, so no case can create one.
INSERT INTO integration_webhooks (id, "connectionId", "workspaceId", scope, "callbackUrl", "remoteWebhookId", status,
  deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified") VALUES
  ('api-test-intwebhook-000001', 'api-test-intconn-000001', 'api-test-workspace-000001', 'board-api-test',
   'https://gaia.example.com/api/v1/integrationhook?connection=api-test-intconn-000001&secret=api-test-not-a-secret',
   'remote-api-test', 'active', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(),
   NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = 'active', "remoteWebhookId" = 'remote-api-test', error = NULL;

INSERT INTO integration_connection_tests (id, "connectionId", status, message, "finishedAt", deleted, "createdUser",
  "createdUserName", "dateCreated", "dateModified") VALUES
  ('api-test-intconntest-000001', 'api-test-intconn-000003', 'passed', 'Connected.', NOW() - INTERVAL '10 minutes',
   FALSE, 'api-test-user-0001', 'API Tester', NOW() - INTERVAL '10 minutes', NOW())
ON CONFLICT (id) DO UPDATE SET status = 'passed', "finishedAt" = NOW() - INTERVAL '10 minutes', deleted = FALSE;

INSERT INTO integration_deliveries (id, "connectionId", "jobId", attempt, operation, outcome, "businessOutcome",
  "errorClass", error, "httpStatus", "remoteRequestId", "responseExcerpt", "durationMs", "createdAt") VALUES
  ('api-test-intdelivery-000001', 'api-test-intconn-000001', 'api-test-job-000001', 1,
   'create_item', 'failed', NULL, 'needs_attention', 'Fake system answered 401.', 401, 'req-api-test',
   '{"message":"Bad credentials"}', 12, NOW())
ON CONFLICT (id) DO NOTHING;

-- Integrations D-013: a link of the connection above between issue 1 and a remote record, read by workspace admins only.
INSERT INTO integration_links (id, "connectionId", "workspaceId", "entityType", "localId", "remoteType", "remoteId",
  "remoteKey", "remoteUrl", "dateCreated", "dateModified") VALUES
  ('api-test-intlink-000001', 'api-test-intconn-000001', 'api-test-workspace-000001', 'Issue', 'api-test-issue-000001',
   'fake.item', 'remote-api-test-1', 'FAKE-1', 'https://fake.example.com/items/1', NOW(), NOW())
ON CONFLICT (id) DO NOTHING;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-mem-workflowrun-get', 'api-test-role-acl-mem', 'workflowrun.get', 1, NOW(), NOW()),
  ('atp-acl-mem-workflowrun-create', 'api-test-role-acl-mem', 'workflowrun.create', 0, NOW(), NOW()),
  ('atp-acl-mem-workflowrunstep-get', 'api-test-role-acl-mem', 'workflowrunstep.get', 1, NOW(), NOW()),
  ('atp-acl-mem-runtoken-get', 'api-test-role-acl-mem', 'runtoken.get', 1, NOW(), NOW());

-- Workspace: the no-setting role is denied each workspace action
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-workspace-get', 'api-test-role-acl-ns', 'workspace.get', 0, NOW(), NOW()),
  ('atp-acl-no-setting-workspace-create', 'api-test-role-acl-ns', 'workspace.create', 0, NOW(), NOW()),
  ('atp-acl-no-setting-workspace-update', 'api-test-role-acl-ns', 'workspace.update', 0, NOW(), NOW()),
  ('atp-acl-no-setting-workspace-delete', 'api-test-role-acl-ns', 'workspace.delete', 0, NOW(), NOW());

-- Workspace: the ACL Agent role is no workspace admin, so it may create agents only in workspaces it is a member of
-- (Workspaces D-006, agaia-5764)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-acl-agent-workspace-update', 'api-test-role-acl-agent', 'workspace.update', 0, NOW(), NOW());

-- Workspace: seed records (gaia-dev scaffold resource)
INSERT INTO workspaces (
  id, "name", "description", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workspace-000001', 'Seed name', 'Seed description', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-workspace-000002', 'Other seed name', 'A second workspace, for cross-workspace refusals', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Workspace membership of the seed records: project 001, agents 1 and 2 and the seed workflow are in the first
-- workspace; agent 3 is in the second; project 002 has none (so it is outside every workspace)
UPDATE projects SET "workspaceId" = 'api-test-workspace-000001', "workspaceJoinedAt" = NOW() WHERE id = 'api-test-project-001';
UPDATE agents SET "workspaceId" = 'api-test-workspace-000001' WHERE id IN ('api-test-agent-000001', 'api-test-agent-000002');
UPDATE agents SET "workspaceId" = 'api-test-workspace-000002' WHERE id = 'api-test-agent-000003';
UPDATE workflows SET "workspaceId" = 'api-test-workspace-000001' WHERE id = 'api-test-workflow-000001';

-- Runattention (Workflows D-021): runs of the seed workflow (workspace 1) that need attention or no longer do. In the
-- member's project 001: a failed run (listed), a failed run that a completed run replays (not listed), and a waiting
-- run whose expected timer on the bulk lane (no test worker drains it) is an hour past its expectBy (listed as
-- overdue). In project 002: a failed run the member may not see. Each prepare puts them back as they were.
INSERT INTO workflow_runs (
  id, "workflowId", "workflowVersion", "triggerNodeId", "eventName", "eventId", "entityType", "entityId",
  "projectId", "replayOfRunId", depth, status, inputs, "startedAt", "finishedAt", deleted, "dateCreated",
  "dateModified"
) VALUES
  ('api-test-workflowrun-attn-01', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-attn-01', 'issue', 'api-test-issue-attn-01', 'api-test-project-001', NULL, 0, 'failed', '{}',
   NOW() - INTERVAL '2 hours', NOW() - INTERVAL '1 hour', FALSE, NOW(), NOW()),
  ('api-test-workflowrun-attn-02', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-attn-02', 'issue', 'api-test-issue-attn-02', 'api-test-project-001', NULL, 0, 'failed', '{}',
   NOW() - INTERVAL '2 hours', NOW() - INTERVAL '1 hour', FALSE, NOW(), NOW()),
  ('api-test-workflowrun-attn-03', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-attn-03', 'issue', 'api-test-issue-attn-02', 'api-test-project-001',
   'api-test-workflowrun-attn-02', 0, 'completed', '{}', NOW(), NOW(), FALSE, NOW(), NOW()),
  ('api-test-workflowrun-attn-04', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-attn-04', 'issue', 'api-test-issue-attn-04', 'api-test-project-001', NULL, 0, 'waiting', '{}',
   NOW() - INTERVAL '3 hours', NULL, FALSE, NOW(), NOW()),
  ('api-test-workflowrun-attn-05', 'api-test-workflow-000001', 1, 'api-test-workflownode-000001', 'issue.created',
   'api-test-event-attn-05', 'issue', 'api-test-issue-attn-05', 'api-test-project-002', NULL, 0, 'failed', '{}',
   NOW() - INTERVAL '2 hours', NOW() - INTERVAL '1 hour', FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = EXCLUDED.status, "projectId" = EXCLUDED."projectId",
  "replayOfRunId" = EXCLUDED."replayOfRunId", "finishedAt" = EXCLUDED."finishedAt";

INSERT INTO jobs (
  id, lane, kind, priority, status, "dueAt", "expectBy", attempts, "maxAttempts", "idempotencyKey", "runId", payload,
  "createdAt"
) VALUES
  ('api-test-job-attn-01', 'bulk', 'workflow.timer', 100, 'queued', NOW() - INTERVAL '2 hours',
   NOW() - INTERVAL '1 hour', 0, 8, 'api-test-job:attn-timer', 'api-test-workflowrun-attn-04', '{}', NOW())
ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status, "dueAt" = EXCLUDED."dueAt", "expectBy" = EXCLUDED."expectBy",
  attempts = 0, "finishedAt" = NULL, "leaseOwner" = NULL, "leaseExpiresAt" = NULL, "cancelRequestedAt" = NULL;

-- The members role reads run attention (scoped to its projects); the no-project role holds runattention.get but is
-- refused project.get, so the group denies it.
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-mem-runattention-get', 'api-test-role-acl-mem', 'runattention.get', 1, NOW(), NOW()),
  ('atp-acl-np-runattention-get', 'api-test-role-acl-np', 'runattention.get', 1, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET allowed = EXCLUDED.allowed;

-- Workflows D-005: an integration flow of workspace 1 with one node. The no-setting role may write workflows, nodes
-- and edges but has workspace.update denied, so it keeps writing business workflows and is refused on this one.
INSERT INTO workflows (
  id, "name", "description", "status", "kind", "version", "workspaceId", "ownerId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workflow-000002', 'API Test Integration Flow', 'Seeded integration flow', 'Draft', 'integration_flow', 0, 'api-test-workspace-000001', 'api-test-user-0001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, "name" = EXCLUDED."name", "kind" = EXCLUDED."kind";
INSERT INTO workflow_nodes (
  id, "workflowId", "category", "kind", "config", "name", "positionX", "positionY", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workflownode-000003', 'api-test-workflow-000002', 'trigger', 'issue.created', '{}', 'Seed integration trigger', 0, 0, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-ns-workflow-create', 'api-test-role-acl-ns', 'workflow.create', 1, NOW(), NOW()),
  ('atp-acl-ns-workflow-update', 'api-test-role-acl-ns', 'workflow.update', 1, NOW(), NOW()),
  ('atp-acl-ns-workflow-delete', 'api-test-role-acl-ns', 'workflow.delete', 1, NOW(), NOW()),
  ('atp-acl-ns-workflownode-create', 'api-test-role-acl-ns', 'workflownode.create', 1, NOW(), NOW()),
  ('atp-acl-ns-workflownode-update', 'api-test-role-acl-ns', 'workflownode.update', 1, NOW(), NOW()),
  ('atp-acl-ns-workflowedge-create', 'api-test-role-acl-ns', 'workflowedge.create', 1, NOW(), NOW())
ON CONFLICT (id) DO NOTHING;

-- Project AI settings (Docs AI): project 001 has AI on with agent 2 (delegable, same workspace); project 002 has it off with no
-- agent; project 003 has it on with a project rate of 0, so every request there is refused over the limit. Rows the cases
-- create are cleared, so a re-run starts from these three.
DELETE FROM projectais;
INSERT INTO projectais (
  id, "projectId", enabled, provider, "agentId", "userRequestsPerHour", "projectRequestsPerHour", "userBudgetUsd", "projectBudgetUsd",
  deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-projectai-001', 'api-test-project-001', TRUE, 'anthropic', 'api-test-agent-000002', 20, 100, 5, 25,
   FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-projectai-002', 'api-test-project-002', FALSE, NULL, NULL, NULL, NULL, NULL, NULL,
   FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-projectai-003', 'api-test-project-003', TRUE, 'anthropic', 'api-test-agent-000001', NULL, 0, NULL, NULL,
   FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW());

-- Doc AI requests (Docs AI, Docassist D-008): one queued request per project, acting agent 2 (the Projectai agent of
-- project 001). Rows the cases create are cleared, so a re-run starts from these two.
DELETE FROM docassists;
INSERT INTO docassists (
  id, "docId", "projectId", kind, prompt, "requestedBy", "agentId", "agentUserId", status,
  deleted, "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docassist-001', 'api-test-doc-000001', 'api-test-project-001', 'ask', 'Seeded question', 'api-test-user-0001',
   'api-test-agent-000002', 'api-test-user-agent2', 'queued', FALSE, 'api-test-user-0001', 'API Tester', NOW()),
  ('api-test-docassist-002', 'api-test-doc-000002', 'api-test-project-002', 'ask', 'Seeded question', 'api-test-user-0001',
   'api-test-agent-000002', 'api-test-user-agent2', 'queued', FALSE, 'api-test-user-0001', 'API Tester', NOW());

-- Doc AI suggestion decisions (Docs AI, Docassistdecision): a rejected suggestion without a reason on request 1
-- (project 001) and an accepted one on request 2 (project 002). Rows the cases create are cleared.
DELETE FROM docassistdecisions;
INSERT INTO docassistdecisions (
  id, "docassistId", "docId", "projectId", "suggestionId", outcome, reason, deleted, "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docassistdecision-001', 'api-test-docassist-001', 'api-test-doc-000001', 'api-test-project-001', 'seeded-suggestion-1',
   'rejected', NULL, FALSE, 'api-test-user-0001', 'API Tester', NOW()),
  ('api-test-docassistdecision-002', 'api-test-docassist-002', 'api-test-doc-000002', 'api-test-project-002', 'seeded-suggestion-2',
   'accepted', NULL, FALSE, 'api-test-user-0001', 'API Tester', NOW());

-- Doc AI opt-outs (Docs AI, Docaioptout): the API tester has opted out of AI on doc 1 (project 001) and doc 2
-- (project 002). Rows the cases create are cleared, so a re-run starts from these two.
DELETE FROM docaioptouts;
INSERT INTO docaioptouts (
  id, "docId", "projectId", "userId", deleted, "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docaioptout-001', 'api-test-doc-000001', 'api-test-project-001', 'api-test-user-0001', FALSE,
   'api-test-user-0001', 'API Tester', NOW()),
  ('api-test-docaioptout-002', 'api-test-doc-000002', 'api-test-project-002', 'api-test-user-0001', FALSE,
   'api-test-user-0001', 'API Tester', NOW());
-- Doc AI totals (Docs AI D-015, view docassisttotals): doc 000010 (project 001) and doc 000011 (project 002) hold runs,
-- decisions and opt-outs on fixed days in 2025, far from the rows the cases create today and outside every rate or
-- budget window. Hand-counted rows of doc 000010:
--   2025-03-01 asked: runs 3 (ask, review, ask rejected over a limit), rejectedRuns 1, tokens 300/130, cost 0.75,
--     decisions accepted 2, edited 1, rejected 1, expired 1 (the edited one arrived on 2025-03-02).
--   2025-03-01 proactive: runs 1, tokens 30/10, cost 0.125, accepted 1 (a deleted decision does not count).
--   2025-03-02 asked: runs 1, tokens 10/5, cost 0.0625, no decisions.
--   2025-03-02 proactive: runs 0 and optOuts 2 (one withdrawn since).
-- optedOutNow is 1 on every row of doc 000010 (the API tester; the members user withdrew). Doc 000011 has one ask on
-- 2025-03-01. Doc 000012 (project 001) is deleted, so its run has no row.
INSERT INTO doc (
  id, "projectId", title, "ownerId", locked, deleted,
  "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-doc-000010', 'api-test-project-001', 'API Tester AI Totals Doc', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000011', 'api-test-project-002', 'API Tester Other AI Totals Doc', 'api-test-user-0001', FALSE, FALSE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doc-000012', 'api-test-project-001', 'API Tester Deleted AI Totals Doc', 'api-test-user-0001', FALSE, TRUE,
   'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = EXCLUDED.deleted, locked = EXCLUDED.locked;

INSERT INTO docassists (
  id, "docId", "projectId", kind, prompt, "requestedBy", "agentId", "agentUserId", status, reason,
  "inputTokens", "outputTokens", "costUsd", deleted, "createdUser", "createdUserName", "dateCreated"
)
SELECT v.id, v.doc, v.project, v.kind, 'Seeded totals run', 'api-test-user-0001', 'api-test-agent-000002',
  'api-test-user-agent2', v.status, v.reason, v.input, v.output, v.cost, FALSE, v.creator, 'API Tester', v.created::timestamp
FROM (VALUES
  ('api-test-docassist-tot-01', 'api-test-doc-000010', 'api-test-project-001', 'ask', 'done', NULL, 100, 50, 0.25, 'api-test-user-0001', '2025-03-01 00:05:00'),
  ('api-test-docassist-tot-02', 'api-test-doc-000010', 'api-test-project-001', 'review', 'done', NULL, 200, 80, 0.5, 'api-test-user-0001', '2025-03-01 12:00:00'),
  ('api-test-docassist-tot-03', 'api-test-doc-000010', 'api-test-project-001', 'ask', 'rejected', 'user_rate', NULL, NULL, NULL, 'api-test-user-0001', '2025-03-01 23:59:00'),
  ('api-test-docassist-tot-04', 'api-test-doc-000010', 'api-test-project-001', 'proactive', 'done', NULL, 30, 10, 0.125, 'api-test-user-agent2', '2025-03-01 09:00:00'),
  ('api-test-docassist-tot-05', 'api-test-doc-000010', 'api-test-project-001', 'ask', 'sent', NULL, 10, 5, 0.0625, 'api-test-user-0001', '2025-03-02 00:00:00'),
  ('api-test-docassist-tot-06', 'api-test-doc-000011', 'api-test-project-002', 'ask', 'done', NULL, 7, 3, 0.5, 'api-test-user-0001', '2025-03-01 10:00:00'),
  ('api-test-docassist-tot-07', 'api-test-doc-000012', 'api-test-project-001', 'ask', 'done', NULL, 1, 1, 1, 'api-test-user-0001', '2025-03-01 10:00:00')
) AS v(id, doc, project, kind, status, reason, input, output, cost, creator, created);

INSERT INTO docassistdecisions (
  id, "docassistId", "docId", "projectId", "suggestionId", outcome, reason, deleted, "createdUser", "createdUserName", "dateCreated"
)
SELECT v.id, v.run, v.doc, v.project, v.suggestion, v.outcome, NULL, v.deleted, 'api-test-user-0001', 'API Tester', v.created::timestamp
FROM (VALUES
  ('api-test-docassistdecision-tot-01', 'api-test-docassist-tot-01', 'api-test-doc-000010', 'api-test-project-001', 'tot-1', 'accepted', FALSE, '2025-03-01 00:10:00'),
  ('api-test-docassistdecision-tot-02', 'api-test-docassist-tot-01', 'api-test-doc-000010', 'api-test-project-001', 'tot-2', 'edited', FALSE, '2025-03-02 08:00:00'),
  ('api-test-docassistdecision-tot-03', 'api-test-docassist-tot-01', 'api-test-doc-000010', 'api-test-project-001', 'tot-3', 'rejected', FALSE, '2025-03-01 00:20:00'),
  ('api-test-docassistdecision-tot-04', 'api-test-docassist-tot-02', 'api-test-doc-000010', 'api-test-project-001', 'tot-4', 'accepted', FALSE, '2025-03-01 12:30:00'),
  ('api-test-docassistdecision-tot-05', 'api-test-docassist-tot-02', 'api-test-doc-000010', 'api-test-project-001', 'tot-5', 'expired', FALSE, '2025-03-01 13:00:00'),
  ('api-test-docassistdecision-tot-06', 'api-test-docassist-tot-04', 'api-test-doc-000010', 'api-test-project-001', 'tot-6', 'accepted', FALSE, '2025-03-01 09:10:00'),
  ('api-test-docassistdecision-tot-07', 'api-test-docassist-tot-04', 'api-test-doc-000010', 'api-test-project-001', 'tot-7', 'rejected', TRUE, '2025-03-01 09:20:00'),
  ('api-test-docassistdecision-tot-08', 'api-test-docassist-tot-06', 'api-test-doc-000011', 'api-test-project-002', 'tot-8', 'accepted', FALSE, '2025-03-01 10:10:00')
) AS v(id, run, doc, project, suggestion, outcome, deleted, created);

INSERT INTO docaioptouts (
  id, "docId", "projectId", "userId", deleted, "createdUser", "createdUserName", "dateCreated"
) VALUES
  ('api-test-docaioptout-tot-01', 'api-test-doc-000010', 'api-test-project-001', 'api-test-user-0001', FALSE,
   'api-test-user-0001', 'API Tester', '2025-03-02 10:00:00'),
  ('api-test-docaioptout-tot-02', 'api-test-doc-000010', 'api-test-project-001', 'api-test-user-acl-mem', TRUE,
   'api-test-user-acl-mem', 'API Tester', '2025-03-02 11:00:00');

-- Repository: the no-setting role may create and update repositories but not read or delete them,
-- and holds no workspace.update, so a create or update is denied on the workspace grant
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-no-setting-repository-get', 'api-test-role-acl-ns', 'repository.get', 0, NOW(), NOW()),
  ('atp-acl-no-setting-repository-create', 'api-test-role-acl-ns', 'repository.create', 1, NOW(), NOW()),
  ('atp-acl-no-setting-repository-update', 'api-test-role-acl-ns', 'repository.update', 1, NOW(), NOW()),
  ('atp-acl-no-setting-repository-delete', 'api-test-role-acl-ns', 'repository.delete', 0, NOW(), NOW());

-- Repository: seed records
INSERT INTO repositories (
  id, "workspaceId", "name", "url", "baseBranch", "description", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-repository-000001', 'api-test-workspace-000001', 'seed-repository', 'https://github.com/projects4me/seed-repository.git', 'main', 'Seed description', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO repositories (
  id, "workspaceId", "name", "url", "baseBranch", "description", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-repository-000002', 'api-test-workspace-000002', 'other-repository', 'https://github.com/projects4me/other-repository.git', 'main', 'Repository of the other workspace', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Runtime binding (D-073, D-074): the seed workspace is bound to the runtime service client, the second
-- workspace to none; the runtime sees only the first workspace's rows
UPDATE workspaces SET "runtimeId" = 'api-test-serviceclient-000001' WHERE id = 'api-test-workspace-000001';

-- Runtime online (Workspaces D-017): a workspace bound to a runtime last used an hour ago, which no profile signs
-- in as, so its runtimeOnline stays false
INSERT INTO serviceclients (
  id, name, kind, status, scopes, "clientId", "lastUsedAt", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-serviceclient-000006', 'API Tester Stale Runtime', 'runtime', 'active', '["workspace.get"]', 'service-api-tester-stale', (NOW() AT TIME ZONE 'UTC') - INTERVAL '1 hour', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, status = 'active', "lastUsedAt" = EXCLUDED."lastUsedAt";

INSERT INTO workspaces (
  id, "name", "shortCode", "description", "runtimeId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workspace-000004', 'Stale runtime workspace', 'apistaleruntime', 'Bound to a runtime not seen for an hour', 'api-test-serviceclient-000006', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE, "runtimeId" = EXCLUDED."runtimeId";

-- Issuelink: seed records (gaia-dev scaffold resource). The second row is an ACL
-- fixture in the other project (it has one issue), written past the validator.
INSERT INTO issuelinks (
  id, "projectId", "sourceIssueId", "targetIssueId", "type", "targetProjectId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-issuelink-000001', 'api-test-project-001', 'api-test-issue-000001', 'api-test-issue-000002', 'blocks', 'api-test-project-001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-issuelink-000002', 'api-test-project-002', 'api-test-issue-000003', 'api-test-issue-000003', 'relates', 'api-test-project-002', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-members-issuelink-get', 'api-test-role-acl-mem', 'issuelink.get', 2, NOW(), NOW()),
  ('atp-acl-members-issuelink-create', 'api-test-role-acl-mem', 'issuelink.create', 1, NOW(), NOW()),
  ('atp-acl-members-issuelink-delete', 'api-test-role-acl-mem', 'issuelink.delete', 1, NOW(), NOW())
ON CONFLICT (id) DO NOTHING;

-- Chat rooms (direct and group threads): a group in the member's project and
-- one in another project, each with its creator as converser. Direct rooms
-- the client cases left behind are deleted, so a rerun can start the same
-- pair's direct room again.
UPDATE chat_rooms SET deleted = 1
WHERE "roomType" = 'direct' AND "projectId" = 'api-test-project-001' AND deleted = 0;

INSERT INTO chat_rooms (
  id, subject, deleted, "createdUser", "modifiedUser", "roomType", "projectId", status, type,
  "createdUserName", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-chatroom-group-01', 'API Test Group', 0, 'api-test-user-0001', 'api-test-user-0001',
   'group', 'api-test-project-001', 'open', 'group', 'API Tester', 'API Tester', NOW(), NOW()),
  ('api-test-chatroom-group-02', 'API Test Other Group', 0, 'api-test-user-0001', 'api-test-user-0001',
   'group', 'api-test-project-002', 'open', 'group', 'API Tester', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0, "roomType" = EXCLUDED."roomType", "projectId" = EXCLUDED."projectId";

INSERT INTO conversers (
  id, "chatRoomId", "userId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-converser-000001', 'api-test-chatroom-group-01', 'api-test-user-0001', 0, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-converser-000002', 'api-test-chatroom-group-02', 'api-test-user-0001', 0, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0;

-- Group rooms a client case added the member to are left as seeded.
UPDATE conversers SET deleted = 1
WHERE "chatRoomId" = 'api-test-chatroom-group-01' AND "userId" <> 'api-test-user-0001' AND deleted = 0;

-- RBAC D-083: a chat room whose only member is the members user, with a
-- comment, a vote, a tag and an activity under it. The admin and the
-- project-only user are not its conversers and see none of it.
INSERT INTO chat_rooms (
  id, subject, deleted, "createdUser", "modifiedUser", "roomType", "projectId", status, type,
  "createdUserName", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-chatroom-priv-03', 'API Test Private Group', 0, 'api-test-user-acl-mem', 'api-test-user-acl-mem',
   'group', 'api-test-project-001', 'open', 'group', 'API Tester', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0, "roomType" = EXCLUDED."roomType", "projectId" = EXCLUDED."projectId";

INSERT INTO conversers (
  id, "chatRoomId", "userId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-converser-priv-03', 'api-test-chatroom-priv-03', 'api-test-user-acl-mem', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0;

UPDATE conversers SET deleted = 1
WHERE "chatRoomId" = 'api-test-chatroom-priv-03' AND "userId" <> 'api-test-user-acl-mem' AND deleted = 0;

INSERT INTO comments (
  id, comment, deleted, "createdUser", "modifiedUser",
  "createdUserName", "modifiedUserName", "relatedTo", "relatedId"
) VALUES (
  'api-test-comment-priv-01', 'Private group comment', 0,
  'api-test-user-acl-mem', 'api-test-user-acl-mem',
  'API Tester', 'API Tester', 'chatrooms', 'api-test-chatroom-priv-03'
)
ON CONFLICT (id) DO UPDATE SET deleted = 0, "relatedTo" = EXCLUDED."relatedTo", "relatedId" = EXCLUDED."relatedId";

INSERT INTO votes (
  id, vote, "createdUser", "modifiedUser", "createdUserName", "modifiedUserName",
  "relatedTo", "relatedId", "dateCreated", "dateModified"
) VALUES
  ('api-test-vote-priv-01', 1, 'api-test-user-acl-mem', 'api-test-user-acl-mem', 'API Tester', 'API Tester',
   'chatroom', 'api-test-chatroom-priv-03', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET "relatedTo" = EXCLUDED."relatedTo", "relatedId" = EXCLUDED."relatedId";

INSERT INTO tagged (id, "tagId", "relatedTo", "relatedId") VALUES
  ('api-test-tagged-priv-01', 'api-test-tag-000001', 'chatroom', 'api-test-chatroom-priv-03')
ON CONFLICT (id) DO UPDATE SET "relatedTo" = EXCLUDED."relatedTo", "relatedId" = EXCLUDED."relatedId";

INSERT INTO activities (
  id, description, "createdUser", "relatedTo", "relatedId", type, "createdUserName", deleted
) VALUES (
  'api-test-activity-priv-01', 'Private group activity', 'api-test-user-acl-mem',
  'chatroom', 'api-test-chatroom-priv-03', 'create', 'API Tester', 0
)
ON CONFLICT (id) DO UPDATE SET deleted = 0, "relatedTo" = EXCLUDED."relatedTo", "relatedId" = EXCLUDED."relatedId";

-- agaia-5466: chat rooms the members user writes to. write-04 holds another
-- person's row (cannot be removed), add-05 takes a new participant, leave-06
-- is left by its only member's own row, direct-07 is a direct room with a
-- fixed pair. The admin is a member of none of them.
INSERT INTO chat_rooms (
  id, subject, deleted, "createdUser", "modifiedUser", "roomType", "projectId", status, type,
  "createdUserName", "modifiedUserName", "dateCreated", "dateModified", "directUserId", "directKey"
) VALUES
  ('api-test-chatroom-write-04', 'API Test Write Group', 0, 'api-test-user-acl-mem', 'api-test-user-acl-mem',
   'group', 'api-test-project-001', 'open', 'group', 'API Tester', 'API Tester', NOW(), NOW(), NULL, NULL),
  ('api-test-chatroom-add-05', 'API Test Add Group', 0, 'api-test-user-acl-mem', 'api-test-user-acl-mem',
   'group', 'api-test-project-001', 'open', 'group', 'API Tester', 'API Tester', NOW(), NOW(), NULL, NULL),
  ('api-test-chatroom-leave-06', 'API Test Leave Group', 0, 'api-test-user-acl-mem', 'api-test-user-acl-mem',
   'group', 'api-test-project-001', 'open', 'group', 'API Tester', 'API Tester', NOW(), NOW(), NULL, NULL),
  ('api-test-chatroom-direct-07', 'API Test Direct', 0, 'api-test-user-acl-mem', 'api-test-user-acl-mem',
   'direct', 'api-test-project-001', 'open', 'direct', 'API Tester', 'API Tester', NOW(), NOW(),
   'api-test-user-0002', 'api-test-user-0002:api-test-user-acl-mem')
ON CONFLICT (id) DO UPDATE SET deleted = 0, subject = EXCLUDED.subject, "roomType" = EXCLUDED."roomType", "projectId" = EXCLUDED."projectId";

INSERT INTO conversers (
  id, "chatRoomId", "userId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-converser-w04-self', 'api-test-chatroom-write-04', 'api-test-user-acl-mem', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-converser-w04-other', 'api-test-chatroom-write-04', 'api-test-user-0002', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-converser-a05-self', 'api-test-chatroom-add-05', 'api-test-user-acl-mem', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-converser-l06-self', 'api-test-chatroom-leave-06', 'api-test-user-acl-mem', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-converser-d07-self', 'api-test-chatroom-direct-07', 'api-test-user-acl-mem', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW()),
  ('api-test-converser-d07-other', 'api-test-chatroom-direct-07', 'api-test-user-0002', 0, 'api-test-user-acl-mem', 'API Tester', 'api-test-user-acl-mem', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = 0;

-- A rerun starts from the seeded people and subjects.
UPDATE conversers SET deleted = 1
WHERE "chatRoomId" IN ('api-test-chatroom-write-04', 'api-test-chatroom-add-05', 'api-test-chatroom-leave-06')
  AND id NOT LIKE 'api-test-converser-%-self' AND id <> 'api-test-converser-w04-other' AND deleted = 0;
UPDATE chat_rooms SET subject = 'API Test Write Group' WHERE id = 'api-test-chatroom-write-04';

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-mem-comment-create', 'api-test-role-acl-mem', 'comment.create', 1, NOW(), NOW()),
  ('atp-acl-mem-converser-create', 'api-test-role-acl-mem', 'converser.create', 1, NOW(), NOW()),
  ('atp-acl-mem-converser-delete', 'api-test-role-acl-mem', 'converser.delete', 1, NOW(), NOW()),
  ('atp-acl-mem-chatroom-update', 'api-test-role-acl-mem', 'chatroom.update', 1, NOW(), NOW())
ON CONFLICT (id) DO NOTHING;

-- Doclink (Docs D-018): a same-project link out of doc 1, and a cross-project
-- link out of and into the members doc (5), whose only links they are
INSERT INTO doclinks (
  id, "projectId", "sourceDocId", "targetDocId", "type", "targetProjectId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-doclink-000001', 'api-test-project-001', 'api-test-doc-000001', 'api-test-doc-000003', 'references', 'api-test-project-001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doclink-000002', 'api-test-project-001', 'api-test-doc-000005', 'api-test-doc-000002', 'relates', 'api-test-project-002', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-doclink-000003', 'api-test-project-002', 'api-test-doc-000002', 'api-test-doc-000005', 'references', 'api-test-project-001', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Agentstate: seed records (gaia-dev scaffold resource)
INSERT INTO agentstates (
  id, "agentId", "workspaceId", "subjectType", "subjectId", "body", "version", "sessionId", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-agentstate-000001', 'api-test-agent-000001', 'api-test-workspace-000001', 'issue', 'api-test-issue-000001', '{"status":"seeded"}', 1, 'api-test-session-1', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-agentstate-000002', 'api-test-agent-000003', 'api-test-workspace-000002', 'idea', 'api-test-idea-000001', '{"status":"in another workspace"}', 1, 'api-test-session-2', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-members-agentstate-get', 'api-test-role-acl-mem', 'agentstate.get', 2, NOW(), NOW()),
  ('atp-acl-members-agentstate-delete', 'api-test-role-acl-mem', 'agentstate.delete', 2, NOW(), NOW()),
  ('atp-acl-members-agentstate-update', 'api-test-role-acl-mem', 'agentstate.update', 2, NOW(), NOW()),
  ('atp-acl-agent-agentstate-get', 'api-test-role-acl-agent', 'agentstate.get', 1, NOW(), NOW()),
  ('atp-acl-agent-agentstate-create', 'api-test-role-acl-agent', 'agentstate.create', 1, NOW(), NOW()),
  ('atp-acl-agent-agentstate-update', 'api-test-role-acl-agent', 'agentstate.update', 1, NOW(), NOW()),
  ('atp-acl-agent-agentstate-delete', 'api-test-role-acl-agent', 'agentstate.delete', 1, NOW(), NOW());

-- Agentlesson: seed records (gaia-dev scaffold resource)
INSERT INTO agentlessons (
  id, "agentId", "workspaceId", "kind", "text", "evidence", "status", "weight", "mergedInto", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-agentlesson-000001', 'api-test-agent-000001', 'api-test-workspace-000001', 'practice', 'Run the changed tests before shipping.', '[{"type":"issue","id":"api-test-issue-000001"}]', 'active', 1, NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW()),
  ('api-test-agentlesson-000002', 'api-test-agent-000003', 'api-test-workspace-000002', 'mistake', 'Do not bundle fixes.', '[{"type":"idea","id":"api-test-idea-000001"}]', 'candidate', 0, NULL, FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-members-agentlesson-get', 'api-test-role-acl-mem', 'agentlesson.get', 2, NOW(), NOW()),
  ('atp-acl-members-agentlesson-update', 'api-test-role-acl-mem', 'agentlesson.update', 2, NOW(), NOW()),
  ('atp-acl-members-agentlesson-delete', 'api-test-role-acl-mem', 'agentlesson.delete', 2, NOW(), NOW()),
  ('atp-acl-agent-agentlesson-get', 'api-test-role-acl-agent', 'agentlesson.get', 1, NOW(), NOW()),
  ('atp-acl-agent-agentlesson-create', 'api-test-role-acl-agent', 'agentlesson.create', 1, NOW(), NOW()),
  ('atp-acl-agent-agentlesson-update', 'api-test-role-acl-agent', 'agentlesson.update', 1, NOW(), NOW()),
  ('atp-acl-agent-agentlesson-delete', 'api-test-role-acl-agent', 'agentlesson.delete', 1, NOW(), NOW());

-- Keep serial in sync after seeding explicit issueNumber values
SELECT setval(
  '"issues_issueNumber_seq"',
  GREATEST((SELECT COALESCE(MAX("issueNumber"), 1) FROM issues), 1)
);

-- Workspace members (Workspaces D-014): a third workspace with two live projects and a deleted one.
-- api-test-user-0001 is in all three (one row, projectCount 2), the agent api-test-user-agent2 in the first,
-- api-test-user-acl-mem in the second. Open issues: user 0001 has one open issue in the first project (a done,
-- a deleted and a deleted-project issue do not count); the agent has one open issue in the second project,
-- where it is no member.
INSERT INTO workspaces (
  id, "name", "description", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workspace-000003', 'Members workspace', 'Holds the workspace member rows', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO projects (
  id, name, "shortCode", type, "modifiedUser", deleted, status,
  "createdUser", "createdUserName", "modifiedUserName", done, "projectManager", "workspaceId"
) VALUES
  ('api-test-project-wsm-1', 'Workspace Members One', 'WSM1', 'software', 'api-test-user-0001', 0, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000003'),
  ('api-test-project-wsm-2', 'Workspace Members Two', 'WSM2', 'software', 'api-test-user-0001', 0, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000003'),
  ('api-test-project-wsm-3', 'Workspace Members Deleted', 'WSM3', 'software', 'api-test-user-0001', 1, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000003')
ON CONFLICT (id) DO UPDATE SET deleted = EXCLUDED.deleted, "workspaceId" = EXCLUDED."workspaceId";

INSERT INTO memberships (
  id, "createdUser", "modifiedUser", "userId", "createdUserName", "modifiedUserName", "projectId"
) VALUES
  ('api-test-membership-wsm-1', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester', 'api-test-project-wsm-1'),
  ('api-test-membership-wsm-2', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester', 'api-test-project-wsm-2'),
  ('api-test-membership-wsm-3', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'API Tester', 'API Tester', 'api-test-project-wsm-3'),
  ('api-test-membership-wsm-4', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-agent2', 'API Tester', 'API Tester', 'api-test-project-wsm-1'),
  ('api-test-membership-wsm-5', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-acl-mem', 'API Tester', 'API Tester', 'api-test-project-wsm-2')
ON CONFLICT (id) DO UPDATE SET "userId" = EXCLUDED."userId", "projectId" = EXCLUDED."projectId";

INSERT INTO issues (
  id, subject, deleted, "createdUser", owner, assignee, "reportedUser", "modifiedUser",
  priority, status, "projectId", "milestoneId", "typeId", "createdUserName", "modifiedUserName",
  "statusId", "projectShortcode", "isPlanned", "isReopened", "issueNumber"
)
SELECT v.id, v.subject, v.deleted, 'api-test-user-0001', 'api-test-user-0001', v.assignee, 'api-test-user-0001',
  'api-test-user-0001', 'low', 'new', v.project, NULL,
  (SELECT id FROM issue_types WHERE system = 1 AND deleted = 0 ORDER BY id LIMIT 1), 'API Tester', 'API Tester',
  (SELECT id FROM issue_statuses WHERE system = 1 AND deleted = 0 AND done = v.done ORDER BY id LIMIT 1),
  v.code, 0, 0, nextval('"issues_issueNumber_seq"')
FROM (VALUES
  ('api-test-issue-wsm-01', 'Workspace member open issue', 0, 'api-test-user-0001', 'api-test-project-wsm-1', 'WSM1', 0),
  ('api-test-issue-wsm-02', 'Workspace member done issue', 0, 'api-test-user-0001', 'api-test-project-wsm-1', 'WSM1', 1),
  ('api-test-issue-wsm-03', 'Workspace member deleted issue', 1, 'api-test-user-0001', 'api-test-project-wsm-1', 'WSM1', 0),
  ('api-test-issue-wsm-04', 'Workspace member deleted project issue', 0, 'api-test-user-0001', 'api-test-project-wsm-3', 'WSM3', 0),
  ('api-test-issue-wsm-05', 'Workspace agent open issue', 0, 'api-test-user-agent2', 'api-test-project-wsm-2', 'WSM2', 0)
) AS v(id, subject, deleted, assignee, project, code, done)
ON CONFLICT (id) DO UPDATE SET deleted = EXCLUDED.deleted, assignee = EXCLUDED.assignee,
  "projectId" = EXCLUDED."projectId", "statusId" = EXCLUDED."statusId";

-- An issue holding a priority label from before the lookup rules (Issues D-001): editing another field still works
INSERT INTO issues (
  id, subject, deleted, "createdUser", owner, assignee, "reportedUser", "modifiedUser",
  priority, status, "projectId", "milestoneId", "typeId", "createdUserName", "modifiedUserName",
  "statusId", "projectShortcode", "isPlanned", "isReopened", "issueNumber"
) VALUES (
  'api-test-issue-legacyp', 'Legacy Priority Issue', 0,
  'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001',
  'Medium', 'new', 'api-test-project-002', NULL,
  (SELECT id FROM issue_types WHERE system = 1 AND deleted = 0 ORDER BY id LIMIT 1), 'API Tester', 'API Tester',
  (SELECT id FROM issue_statuses WHERE system = 1 AND deleted = 0 AND done = 0 ORDER BY id LIMIT 1),
  'P4MM', 0, 0, nextval('"issues_issueNumber_seq"')
)
ON CONFLICT (id) DO UPDATE SET subject = EXCLUDED.subject, deleted = 0, priority = EXCLUDED.priority;

-- Workspace members ACL: the no-setting role reads members but not workspaces (group denial); the members
-- role is refused workspacemember.get (module denial)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-ns-wsmember-get', 'api-test-role-acl-ns', 'workspacemember.get', 1, NOW(), NOW()),
  ('atp-acl-mem-wsmember-get', 'api-test-role-acl-mem', 'workspacemember.get', 0, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET allowed = EXCLUDED.allowed;

-- Workspace milestones (Workspaces D-020): a fifth workspace with three live projects and a deleted one.
-- "Release 1" is open in all three live projects (one row, projectCount 3, in_progress because one is); its
-- issues: two in the first project (one done; a deleted one does not count), one open in the second, one done in
-- the third: issueCount 4, doneIssueCount 2. A completed and a deleted "Release 1", and one in the deleted
-- project, each hold an open issue that does not count. "Sprint 9" is planned in the first project only and ends
-- first. "Shipped" is completed and has no row.
INSERT INTO workspaces (
  id, "name", "shortCode", "description", deleted, "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified"
) VALUES
  ('api-test-workspace-000005', 'Milestones workspace', 'apimilestones', 'Holds the workspace milestone rows', FALSE, 'api-test-user-0001', 'API Tester', 'api-test-user-0001', 'API Tester', NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

INSERT INTO projects (
  id, name, "shortCode", type, "modifiedUser", deleted, status,
  "createdUser", "createdUserName", "modifiedUserName", done, "projectManager", "workspaceId"
) VALUES
  ('api-test-project-wsms-1', 'Workspace Milestones One', 'WMS1', 'software', 'api-test-user-0001', 0, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000005'),
  ('api-test-project-wsms-2', 'Workspace Milestones Two', 'WMS2', 'software', 'api-test-user-0001', 0, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000005'),
  ('api-test-project-wsms-3', 'Workspace Milestones Three', 'WMS3', 'software', 'api-test-user-0001', 0, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000005'),
  ('api-test-project-wsms-4', 'Workspace Milestones Deleted', 'WMS4', 'software', 'api-test-user-0001', 1, 'new',
   'api-test-user-0001', 'API Tester', 'API Tester', 0, 'api-test-user-0001', 'api-test-workspace-000005')
ON CONFLICT (id) DO UPDATE SET deleted = EXCLUDED.deleted, "workspaceId" = EXCLUDED."workspaceId";

INSERT INTO milestones (
  id, name, deleted, "createdUser", "modifiedUser", status, "milestoneType", "projectId",
  "createdUserName", "modifiedUserName", "startDate", "endDate"
)
SELECT v.id, v.name, v.deleted, 'api-test-user-0001', 'api-test-user-0001', v.status, 'milestone', v.project,
  'API Tester', 'API Tester', v.starts::date, v.ends::date
FROM (VALUES
  ('api-test-milestone-wsms-1', 'Release 1', 0, 'planned', 'api-test-project-wsms-1', '2026-01-10', '2026-03-01'),
  ('api-test-milestone-wsms-2', 'Release 1', 0, 'in_progress', 'api-test-project-wsms-2', '2026-01-01', '2026-02-01'),
  ('api-test-milestone-wsms-3', 'Release 1', 0, 'planned', 'api-test-project-wsms-3', '2026-02-01', '2026-04-01'),
  ('api-test-milestone-wsms-4', 'Release 1', 0, 'planned', 'api-test-project-wsms-4', '2025-01-01', '2027-01-01'),
  ('api-test-milestone-wsms-5', 'Release 1', 0, 'completed', 'api-test-project-wsms-1', '2025-01-01', '2027-01-01'),
  ('api-test-milestone-wsms-6', 'Release 1', 1, 'planned', 'api-test-project-wsms-2', '2025-01-01', '2027-01-01'),
  ('api-test-milestone-wsms-7', 'Sprint 9', 0, 'planned', 'api-test-project-wsms-1', '2026-01-01', '2026-01-15'),
  ('api-test-milestone-wsms-8', 'Shipped', 0, 'completed', 'api-test-project-wsms-1', '2025-01-01', '2025-02-01')
) AS v(id, name, deleted, status, project, starts, ends)
ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, deleted = EXCLUDED.deleted, status = EXCLUDED.status,
  "projectId" = EXCLUDED."projectId", "startDate" = EXCLUDED."startDate", "endDate" = EXCLUDED."endDate";

INSERT INTO issues (
  id, subject, deleted, "createdUser", owner, assignee, "reportedUser", "modifiedUser",
  priority, status, "projectId", "milestoneId", "typeId", "createdUserName", "modifiedUserName",
  "statusId", "projectShortcode", "isPlanned", "isReopened", "issueNumber"
)
SELECT v.id, v.subject, v.deleted, 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001', 'api-test-user-0001',
  'api-test-user-0001', 'low', 'new', v.project, v.milestone,
  (SELECT id FROM issue_types WHERE system = 1 AND deleted = 0 ORDER BY id LIMIT 1), 'API Tester', 'API Tester',
  (SELECT id FROM issue_statuses WHERE system = 1 AND deleted = 0 AND done = v.done ORDER BY id LIMIT 1),
  v.code, 0, 0, nextval('"issues_issueNumber_seq"')
FROM (VALUES
  ('api-test-issue-wsms-01', 'Release open issue', 0, 'api-test-project-wsms-1', 'api-test-milestone-wsms-1', 'WMS1', 0),
  ('api-test-issue-wsms-02', 'Release done issue', 0, 'api-test-project-wsms-1', 'api-test-milestone-wsms-1', 'WMS1', 1),
  ('api-test-issue-wsms-03', 'Release deleted issue', 1, 'api-test-project-wsms-1', 'api-test-milestone-wsms-1', 'WMS1', 0),
  ('api-test-issue-wsms-04', 'Release second project issue', 0, 'api-test-project-wsms-2', 'api-test-milestone-wsms-2', 'WMS2', 0),
  ('api-test-issue-wsms-05', 'Release project C issue', 0, 'api-test-project-wsms-3', 'api-test-milestone-wsms-3', 'WMS3', 1),
  ('api-test-issue-wsms-06', 'Release deleted project issue', 0, 'api-test-project-wsms-4', 'api-test-milestone-wsms-4', 'WMS4', 0),
  ('api-test-issue-wsms-07', 'Release completed milestone issue', 0, 'api-test-project-wsms-1', 'api-test-milestone-wsms-5', 'WMS1', 0),
  ('api-test-issue-wsms-08', 'Release deleted milestone issue', 0, 'api-test-project-wsms-2', 'api-test-milestone-wsms-6', 'WMS2', 0)
) AS v(id, subject, deleted, project, milestone, code, done)
ON CONFLICT (id) DO UPDATE SET deleted = EXCLUDED.deleted, "projectId" = EXCLUDED."projectId",
  "milestoneId" = EXCLUDED."milestoneId", "statusId" = EXCLUDED."statusId";

-- Workspace milestones ACL: the no-setting role reads workspace milestones but not workspaces (group denial); the
-- members role is refused workspacemilestone.get (module denial)
INSERT INTO permissions (id, "roleId", "resourceName", allowed, "dateCreated", "dateModified")
VALUES
  ('atp-acl-ns-wsmilestone-get', 'api-test-role-acl-ns', 'workspacemilestone.get', 1, NOW(), NOW()),
  ('atp-acl-mem-wsmilestone-get', 'api-test-role-acl-mem', 'workspacemilestone.get', 0, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET allowed = EXCLUDED.allowed;

-- Agent blocks and events (Agent runtime D-001): a block of agent 2 (its workspace is bound to the serviceRuntime
-- client) on an issue of the members' project, and one of agent 3 (another workspace) on an issue of another
-- project, each with its blocked event. Members read the first, the runtime reads and changes only the first,
-- observability reads both.
INSERT INTO agent_blocks (
  id, "issueId", "projectId", "agentId", step, class, signature, "signatureHash", reason, detail, status, "retryCount",
  "firstBlockedAt", "lastBlockedAt", "nextRetryAt", "resolvedAt", resolution, "resolvedByIssueId", "blockerIssueId",
  "serviceClientId", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-agentblock-000001', 'api-test-issue-000001', 'api-test-project-001', 'api-test-agent-000002', 'ci_fix',
   NULL, 'seeded ci failure', encode(sha256('seeded ci failure'::bytea), 'hex'), 'CI failed', NULL, 'open', 0,
   NOW(), NOW(), NULL, NULL, NULL, NULL, NULL, 'service-api-tester-runtime', FALSE, NOW(), NOW()),
  ('api-test-agentblock-000002', 'api-test-issue-000003', 'api-test-project-002', 'api-test-agent-000003', 'implement',
   NULL, 'seeded other block', encode(sha256('seeded other block'::bytea), 'hex'), 'Stack down', NULL, 'open', 0,
   NOW(), NOW(), NULL, NULL, NULL, NULL, NULL, 'service-api-tester-runtime', FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET status = 'open', "retryCount" = 0, resolution = NULL, "resolvedAt" = NULL,
  "resolvedByIssueId" = NULL, "nextRetryAt" = NULL, deleted = FALSE;

INSERT INTO agent_events (
  id, "issueId", "projectId", "agentId", "blockId", kind, "at", note, "serviceClientId", deleted, "dateCreated", "dateModified"
) VALUES
  ('api-test-agentevent-000001', 'api-test-issue-000001', 'api-test-project-001', 'api-test-agent-000002',
   'api-test-agentblock-000001', 'blocked', NOW(), 'CI failed', 'service-api-tester-runtime', FALSE, NOW(), NOW()),
  ('api-test-agentevent-000002', 'api-test-issue-000003', 'api-test-project-002', 'api-test-agent-000003',
   'api-test-agentblock-000002', 'blocked', NOW(), 'Stack down', 'service-api-tester-runtime', FALSE, NOW(), NOW())
ON CONFLICT (id) DO UPDATE SET deleted = FALSE;

-- Refresh auth materialized views when present (used by RLS helpers)
DO $$
BEGIN
  IF EXISTS (
    SELECT 1 FROM pg_matviews WHERE schemaname = 'auth' AND matviewname = 'accessible_issues'
  ) THEN
    REFRESH MATERIALIZED VIEW auth.accessible_issues;
  END IF;
END $$;

COMMIT;
SQL

echo "==> Writing fixtures JSON for portable api-tester (IDs read from seeded DB)"
BUG_TYPE_ID="$(psql_db "$TEST_DB" -Atc "SELECT id FROM issue_types WHERE system=1 AND name IN ('bug','Bug') AND deleted=0 LIMIT 1")"
NEW_STATUS_ID="$(psql_db "$TEST_DB" -Atc "SELECT id FROM issue_statuses WHERE system=1 AND name='new' AND deleted=0 LIMIT 1")"
DONE_STATUS_ID="$(psql_db "$TEST_DB" -Atc "SELECT id FROM issue_statuses WHERE system=1 AND done=1 AND deleted=0 ORDER BY (name <> 'done'), id LIMIT 1")"
python3 - <<PY
import json, os
path = """${FIXTURES_OUT}"""
data = {
  "description": "Generated by Gaia harness prepare-test-db.sh from pr4m-shaped seed data.",
  "auth": {
    "clientId": "projects4me",
    "clientSecret": "06110fb83488715ca69057f4a7cedf93",
    "email": "api-tester@example.com",
    "password": "unit-testing",
    "tokenPath": "/api/v1/token"
  },
  "authProfiles": {
    "aclNoProject": {
      "email": "api-tester-acl-noproject@example.com",
      "password": "unit-testing"
    },
    "aclProjectOnly": {
      "email": "api-tester-acl-project@example.com",
      "password": "unit-testing"
    },
    "aclFields": {
      "email": "api-tester-acl-fields@example.com",
      "password": "unit-testing"
    },
    "aclNoConversation": {
      "email": "api-tester-acl-noconv@example.com",
      "password": "unit-testing"
    },
    "aclMembers": {
      "email": "api-tester-acl-members@example.com",
      "password": "unit-testing"
    },
    "aclNoSetting": {
      "email": "api-tester-acl-nosetting@example.com",
      "password": "unit-testing"
    },
    "aclAgent": {
      "email": "api-tester-acl-agent@example.com",
      "grantType": "client_credentials",
      "clientId": "agent-api-tester-acl-agent",
      "clientSecret": "p4m_cs_api-tester-acl-agent-not-a-real-secret"
    },
    "serviceRuntime": {
      "grantType": "client_credentials",
      "clientId": "service-api-tester-runtime",
      "clientSecret": "p4m_cs_api-tester-service-runtime-not-a-real-secret"
    },
    "serviceUnboundRuntime": {
      "grantType": "client_credentials",
      "clientId": "service-api-tester-unbound",
      "clientSecret": "p4m_cs_api-tester-service-runtime-not-a-real-secret"
    },
    "serviceHermes": {
      "grantType": "client_credentials",
      "clientId": "service-api-tester-hermes",
      "clientSecret": "p4m_cs_api-tester-service-runtime-not-a-real-secret"
    },
    "serviceMnemosyne": {
      "grantType": "client_credentials",
      "clientId": "service-api-tester-mnemosyne",
      "clientSecret": "p4m_cs_api-tester-service-runtime-not-a-real-secret"
    },
    "serviceObservability": {
      "grantType": "client_credentials",
      "clientId": "service-api-tester-observability",
      "clientSecret": "p4m_cs_api-tester-service-runtime-not-a-real-secret"
    },
    "serviceAres": {
      "grantType": "client_credentials",
      "clientId": "service-api-tester-ares",
      "clientSecret": "p4m_cs_api-tester-service-runtime-not-a-real-secret"
    },
    "aclScopedToken": {
      "email": "api-tester-acl-agent@example.com",
      "grantType": "client_credentials",
      "clientId": "agent-api-tester-scoped",
      "clientSecret": "p4m_cs_api-tester-acl-agent-not-a-real-secret"
    }
  },
  "values": {
    "userId": "api-test-user-0001",
    "overdueId": "59603967-cfc8-9742-38fc-d9ae24c05a6f",
    "memberUserId": "api-test-user-0002",
    "projectId": "api-test-project-001",
    "otherProjectId": "api-test-project-002",
    "projectShortcode": "ATP",
    "issueId": "api-test-issue-000001",
    "otherProjectIssueId": "api-test-issue-000003",
    "issueSubject": "API Tester Seed Issue",
    "milestoneId": "api-test-milestone-01",
    "roleId": "1",
    "developerRoleId": "3",
    "membershipId": "api-test-membership-1",
    "issuestatusId": """${NEW_STATUS_ID}""" or "api-test-issuestatus1",
    "doneIssuestatusId": """${DONE_STATUS_ID}""" or "api-test-issuestatus-done",
    "issuetypeId": """${BUG_TYPE_ID}""" or "api-test-issuetype-01",
    "systemnotificationId": "api-test-sysnotif-01",
    "systemnotificationrecipientId": "api-test-sysnotifrec01",
    "conversationroomId": "api-test-convroom-001",
    "voteConversationroomId": "api-test-convroom-cnt-vote",
    "emptyConversationroomId": "api-test-convroom-cnt-empty",
    "otherProjectConversationroomId": "api-test-convroom-cnt-other",
    "commentId": "api-test-comment-000001",
    "issueCommentId": "api-test-comment-000002",
    "docId": "api-test-doc-000001",
    "otherProjectDocId": "api-test-doc-000002",
    "tagId": "api-test-tag-000001",
    "otherProjectTagId": "api-test-tag-000002",
    "taggedId": "api-test-tagged-00001",
    "otherProjectTaggedId": "api-test-tagged-00002",
    "backlogIssueId": "api-test-issue-000002",
    "doccontentDocId": "api-test-doc-000003",
    "contentClientDocId": "api-test-doc-000004",
    "doccontentId": "api-test-doccontent-0001",
    "otherProjectDoccontentId": "api-test-doccontent-0002",
    "membersDocId": "api-test-doc-000005",
    "membersLockedDocId": "api-test-doc-000006",
    "lockedDocId": "api-test-doc-000007",
    "aiLimitedDocId": "api-test-doc-000008",
    "proactiveDocId": "api-test-doc-000009",
    "lockedDoccontentId": "api-test-doccontent-0003",
    "docversionstateId": "api-test-docverstate-001",
    "otherProjectDocversionstateId": "api-test-docverstate-002",
    "docversionId": "api-test-docversion-001",
    "otherProjectDocversionId": "api-test-docversion-002",
    "docversionSpareStateId": "api-test-docverstate-003",
    "docassistId": "api-test-docassist-001",
    "otherProjectDocassistId": "api-test-docassist-002",
    "docassistdecisionId": "api-test-docassistdecision-001",
    "otherProjectDocassistdecisionId": "api-test-docassistdecision-002",
    "docaioptoutId": "api-test-docaioptout-001",
    "otherProjectDocaioptoutId": "api-test-docaioptout-002",
    "totalsDocId": "api-test-doc-000010",
    "otherProjectTotalsDocId": "api-test-doc-000011",
    "docassisttotalId": "f0acfb40-f6ba-bd21-820c-f245b9e2b8ba",
    "proactiveDocassisttotalId": "88f0b68a-2f61-355e-750b-116b14c325af",
    "laterDocassisttotalId": "14cf9d69-89bc-06d4-871b-ff8c5712075f",
    "optOutDocassisttotalId": "825801d1-7e8b-ab7a-db6e-5744900ddfb6",
    "otherProjectDocassisttotalId": "d6ffa91c-69aa-cc45-075a-364a2f2032f5",
    "projectaiId": "api-test-projectai-001",
    "otherProjectProjectaiId": "api-test-projectai-002",
    "ideaId": "api-test-idea-000001",
    "otherProjectIdeaId": "api-test-idea-000002",
    "ideamessageId": "api-test-ideamsg-00001",
    "otherProjectIdeamessageId": "api-test-ideamsg-00002",
    "ideaplanId": "api-test-ideaplan-0001",
    "otherProjectIdeaplanId": "api-test-ideaplan-0002",
    "ideaplanissueId": "api-test-ideaplanis-01",
    "otherProjectIdeaplanissueId": "api-test-ideaplanis-02",
    "ideaUploadId": "api-test-upload-idea-01",
    "otherProjectIdeaUploadId": "api-test-upload-idea-02",
    "issueUploadId": "api-test-upload-issue-01",
    "otherProjectIssueUploadId": "api-test-upload-issue-02",
    "activityId": "api-test-activity-0001",
    "timelogId": "api-test-timelog-00001",
    "dashboardId": "api-test-dashboard-001",
    "savedsearchId": "api-test-savedsearch1",
    "agentId": "api-test-agent-000001",
    "agentUserId": "api-test-user-acl-agent",
    "otherAgentId": "api-test-agent-000002",
    "inactiveAgentId": "api-test-agent-000003",
    "agentblockId": "api-test-agentblock-000001",
    "otherProjectAgentblockId": "api-test-agentblock-000002",
    "agenteventId": "api-test-agentevent-000001",
    "otherProjectAgenteventId": "api-test-agentevent-000002",
    "otherAgentUserId": "api-test-user-agent2",
    "agentRoleId": "api-test-role-acl-agent",
    "agentUserroleId": "api-test-userrole-acl-agent",
    "agentPermissionId": "atp-acl-acl-agent-agent-get",
    "agentcredentialId": "api-test-agentcredential-000001",
    "serviceclientId": "api-test-serviceclient-000001",
    "jobId": "api-test-job-000001",
    "jobattemptId": "api-test-jobattempt-000001",
    "integrationdeliveryId": "api-test-intdelivery-000001",
    "integrationlinkId": "api-test-intlink-000001",
    "queuedJobId": "api-test-job-000002",
    "succeededJobId": "api-test-job-000003",
    "runJobId": "api-test-job-000004",
    "cancelRunId": "api-test-workflowrun-000004",
    "endedRunId": "api-test-workflowrun-000001",
    "otherServiceclientId": "api-test-serviceclient-000002",
    "serviceenrollmentId": "api-test-serviceenrollment-000001",
    "serviceenrollmentPollToken": "api-tester-expired-poll-token",
    "toolserverId": "api-test-toolserver-000001",
    "toolId": "api-test-tool-000001",
    "otherWorkspaceId": "api-test-workspace-000002",
    "otherRepositoryId": "api-test-repository-000002",
    "otherWorkspaceToolserverId": "api-test-toolserver-000002",
    "otherWorkspaceToolId": "api-test-tool-000002",
    "otherWorkspaceSkillId": "api-test-skill-000002",
    "agenttoolId": "api-test-agenttool-000001",
    "useridentityId": "api-test-useridentity-000001",
    "otherUseridentityId": "api-test-useridentity-000002",
    "skillId": "api-test-skill-000001",
    "agentskillId": "api-test-agentskill-000001",
    "workflowId": "api-test-workflow-000001",
    "integrationFlowId": "api-test-workflow-000002",
    "integrationFlowNodeId": "api-test-workflownode-000003",
    "workflownodeId": "api-test-workflownode-000001",
    "workflowedgeId": "api-test-workflowedge-000001",
    "workflowreferenceId": "api-test-workflowreference-000001",
    "workflowrunId": "api-test-workflowrun-000001",
    "otherProjectWorkflowrunId": "api-test-workflowrun-000002",
    "workflowrunstepId": "api-test-workflowrunstep-000001",
    "otherProjectWorkflowrunstepId": "api-test-workflowrunstep-000002",
    "runtokenId": "api-test-runtoken-000001",
    "otherProjectRuntokenId": "api-test-runtoken-000002",
    "failedRunattentionId": "d4de3cae-d023-5d24-3c45-ce452d324d40",
    "replayedRunattentionId": "124088dc-7b2b-9a50-bd4c-6806d26a5f7a",
    "overdueRunattentionId": "bbb854dd-1e4b-319f-b2c4-07a028b79ae4",
    "otherProjectRunattentionId": "a4c4ef12-1c4e-0fd9-e07b-f388b1844411",
    "workflowactorstepId": "api-test-workflowactorstep-000001",
    "otherWorkflowactorstepId": "api-test-workflowactorstep-000002",
    "userTaskWorkflowactorstepId": "api-test-workflowactorstep-000003",
    "otherUserTaskWorkflowactorstepId": "api-test-workflowactorstep-000004",
    "workspaceId": "api-test-workspace-000001",
    "memberWorkspaceId": "api-test-workspace-000003",
    "staleRuntimeWorkspaceId": "api-test-workspace-000004",
    "workspacememberId": "12bb5dc3-bc0d-62d0-b066-7ef18000b3b8",
    "agentWorkspacememberId": "66c3a7da-ba5f-1a20-1c45-7768d05a39c2",
    "aclMemWorkspacememberId": "2cb5df70-7dcb-7013-fd55-c404cbf7f256",
    "milestoneWorkspaceId": "api-test-workspace-000005",
    "workspacemilestoneId": "f71f4371-0003-21d3-2f92-eabb5aeed838",
    "sprintWorkspacemilestoneId": "a57ea343-181e-19cf-dad9-f0b4370f32e1",
    "repositoryId": "api-test-repository-000001",
    "issuelinkId": "api-test-issuelink-000001",
    "otherProjectIssuelinkId": "api-test-issuelink-000002",
    "chatroomId": "api-test-chatroom-group-01",
    "converserId": "api-test-converser-000001",
    "otherProjectConverserId": "api-test-converser-000002",
    "otherProjectChatroomId": "api-test-chatroom-group-02",
    "privateChatroomId": "api-test-chatroom-priv-03",
    "privateConverserId": "api-test-converser-priv-03",
    "privateCommentId": "api-test-comment-priv-01",
    "privateVoteId": "api-test-vote-priv-01",
    "privateTaggedId": "api-test-tagged-priv-01",
    "privateActivityId": "api-test-activity-priv-01",
    "writeChatroomId": "api-test-chatroom-write-04",
    "writeOtherConverserId": "api-test-converser-w04-other",
    "addChatroomId": "api-test-chatroom-add-05",
    "leaveChatroomId": "api-test-chatroom-leave-06",
    "leaveConverserId": "api-test-converser-l06-self",
    "directWriteChatroomId": "api-test-chatroom-direct-07",
    "directWriteConverserId": "api-test-converser-d07-self",
    "writeAdminUserId": "api-test-user-0001",
    "aclMembersUserId": "api-test-user-acl-mem",
    "doclinkId": "api-test-doclink-000001",
    "crossProjectDoclinkId": "api-test-doclink-000002",
    "otherProjectDoclinkId": "api-test-doclink-000003",
    "agentstateId": "api-test-agentstate-000001",
    "otherAgentstateId": "api-test-agentstate-000002",
    "agentlessonId": "api-test-agentlesson-000001",
    "otherAgentlessonId": "api-test-agentlesson-000002",
    "params.c_id": "api-test-convroom-001",
    "params.issue_number": "1",
    "milestone.id": "api-test-milestone-01",
    "this.trackedProject.getProjectId()": "api-test-project-001"
  }
}
os.makedirs(os.path.dirname(path), exist_ok=True)
with open(path, "w") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
print("Wrote", path)
print("issuetypeId=", data["values"]["issuetypeId"])
print("issuestatusId=", data["values"]["issuestatusId"])
PY

echo "==> Done preparing $TEST_DB"
echo
echo "Env ready. Point api-tester at a running API, e.g.:"
echo "  ./tools/api-tester/harness/use-test-db.sh   # optional: local gaia-test on :8081"
echo "  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode backend"
echo "  ./tools/api-tester/harness/run-api-tests.sh --base-uri http://localhost:8081 --mode acl"
