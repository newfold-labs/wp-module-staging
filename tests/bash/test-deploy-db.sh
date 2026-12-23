#!/usr/bin/env bash
#
# Unit tests for deploy_db() in lib/.staging:
#   - Pre-deploy production backup uses mysqldump/mariadb-dump with privilege-safe flags
#     (--no-tablespaces, --skip-lock-tables, --add-drop-table) and scopes to production tables
#   - Backup failure logs stderr + verification details and aborts before touching production
#   - fail_and_exit() disarms the _on_exit trap so it never emits a duplicate
#     "Unable to import database" error or overwrites nfd-staging-deploy-result.json
#
# Sources lib/.staging directly and stubs wp/mysqldump/helpers so no live WordPress or MySQL
# server is required. Portable across macOS bash 3.2 and Linux bash 4+.
#
# Run: bash tests/bash/test-deploy-db.sh

# shellcheck disable=SC2034

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STAGING_SCRIPT="$SCRIPT_DIR/../../lib/.staging"

if [ ! -f "$STAGING_SCRIPT" ]; then
  echo "FATAL: cannot find lib/.staging at $STAGING_SCRIPT" >&2
  exit 1
fi

PASS=0
FAIL=0

ok() {
  PASS=$((PASS + 1))
  echo "  ok   - $1"
}

fail() {
  FAIL=$((FAIL + 1))
  echo "  FAIL - $1"
  [ -n "${2:-}" ] && echo "         $2"
}

assert_eq() {
  local expected="$1" actual="$2" label="$3"
  if [ "$expected" = "$actual" ]; then
    ok "$label"
  else
    fail "$label" "expected [$expected], got [$actual]"
  fi
}

assert_contains() {
  local haystack="$1" needle="$2" label="$3"
  case "$haystack" in
    *"$needle"*) ok "$label" ;;
    *) fail "$label" "expected output to contain [$needle], got [$haystack]" ;;
  esac
}

assert_not_contains() {
  local haystack="$1" needle="$2" label="$3"
  case "$haystack" in
    *"$needle"*) fail "$label" "expected output NOT to contain [$needle], got [$haystack]" ;;
    *) ok "$label" ;;
  esac
}

TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TMP_ROOT"' EXIT

setup_sandbox() {
  local case_dir="$1"
  mkdir -p "$case_dir/prod/nfd-private" \
           "$case_dir/prod/staging/4242" \
           "$case_dir/bin"

  printf '<?php\n$table_prefix = '\''st_'\'';\n' > "$case_dir/prod/staging/4242/wp-config.php"
  : > "$case_dir/stub.log"
}

# --- Test 1: Backup uses mysqldump with privilege-safe flags & production tables ---
echo "== deploy_db production backup uses mysqldump with --no-tablespaces --skip-lock-tables =="
CASE1="$TMP_ROOT/case1"
setup_sandbox "$CASE1"

cat > "$CASE1/bin/mysqldump" <<'EOF'
#!/usr/bin/env bash
echo "mysqldump $*" >> "$STUB_LOG"
printf -- "-- MySQL dump\nDROP TABLE IF EXISTS \`wp_options\`;\nCREATE TABLE \`wp_options\` (id INT);\n"
exit 0
EOF
chmod +x "$CASE1/bin/mysqldump"

cat > "$CASE1/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"
# Strip --exec=... wrapper arg if present
args=("$@")
if [[ "${1:-}" == --exec=* ]]; then
  shift
fi
case "$1 $2" in
  "db export")
    echo "ERROR: wp db export should not be called when mysqldump is available" >&2
    exit 2
    ;;
  "db tables")
    echo "st_options,st_posts"
    exit 0
    ;;
  "eval "*)
    echo "utf8mb4"
    exit 0
    ;;
  "db import"|"db query"|"option update"|"option delete"|"search-replace "*)
    exit 0
    ;;
  *)
    exit 0
    ;;
esac
EOF
chmod +x "$CASE1/bin/wp"

OUT1=$(
  export PATH="$CASE1/bin:$PATH"
  export STUB_LOG="$CASE1/stub.log"
  export NFD_DEPLOY_COMMAND="deploy_db"
  export NFD_DEPLOY_STARTED_AT="1700000001"

  # shellcheck source=/dev/null
  set -- deploy_db tok "$CASE1/prod" "$CASE1/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
  source "$STAGING_SCRIPT"
  set +e
  trap - EXIT

  DB_HOST="localhost"
  DB_NAME="testdb"
  DB_USER="testuser"
  DB_PASS="testpass"
  DB_PREFIX="wp_"
  PRODUCTION_TABLES="wp_options,wp_posts"
  LOG_FILE="$CASE1/prod/nfd-private/nfd-staging.log"

  # Stub downstream steps after backup so we exercise the full deploy_db success path cleanly
  drop_views_and_tables() { echo "drop_views_and_tables $*" >> "$STUB_LOG"; }
  dump_schema_only() { echo "dump_schema_only $*" >> "$STUB_LOG"; printf 'CREATE TABLE `st_options` (id INT);\n' > "$1"; return 0; }
  rewrite_dump_prefixes() { echo "rewrite_dump_prefixes $*" >> "$STUB_LOG"; return 0; }
  normalize_fk_names() { echo "normalize_fk_names $*" >> "$STUB_LOG"; return 0; }
  copy_table_data_server_side() { echo "copy_table_data_server_side $*" >> "$STUB_LOG"; return 0; }
  copy_triggers() { echo "copy_triggers $*" >> "$STUB_LOG"; return 0; }
  search_replace_paced() { echo "search_replace_paced $*" >> "$STUB_LOG"; return 0; }
  rename_prefixed_keys_to_production() { echo "rename_prefixed_keys_to_production $*" >> "$STUB_LOG"; return 0; }
  copy_staging_config_option() { echo "copy_staging_config_option $*" >> "$STUB_LOG"; return 0; }
  resync_cached_options() { echo "resync_cached_options" >> "$STUB_LOG"; }
  release_staging_lock() { echo "release_staging_lock" >> "$STUB_LOG"; }

  deploy_db
)
RC1=$?
STUB1="$(cat "$CASE1/stub.log")"
RESULT1="$(cat "$CASE1/prod/nfd-private/nfd-staging-deploy-result.json" 2>/dev/null || true)"

assert_eq "0" "$RC1" "deploy_db exits 0 when mysqldump succeeds"
assert_contains "$OUT1" '"status":"success"' "deploy_db prints success JSON"
assert_contains "$STUB1" "mysqldump " "backup invokes mysqldump binary directly"
assert_contains "$STUB1" "--no-tablespaces" "backup passes --no-tablespaces"
assert_contains "$STUB1" "--skip-lock-tables" "backup passes --skip-lock-tables"
assert_contains "$STUB1" "--add-drop-table" "backup passes --add-drop-table"
assert_contains "$STUB1" "wp_options wp_posts" "backup scopes dump to production tables"
assert_not_contains "$STUB1" "db export" "backup does not invoke wp db export when mysqldump is available"
assert_contains "$RESULT1" '"status":"success"' "deploy result JSON records success"

# --- Test 2: Backup failure logs stderr + diagnostics and does NOT emit duplicate Unable to import database ---
echo "== deploy_db backup failure logs diagnostics and does not overwrite error via _on_exit =="
CASE2="$TMP_ROOT/case2"
setup_sandbox "$CASE2"

cat > "$CASE2/bin/mysqldump" <<'EOF'
#!/usr/bin/env bash
echo "mysqldump $*" >> "$STUB_LOG"
echo "mysqldump: Error: 'Access denied; you need the PROCESS privilege' when trying to dump tablespaces" >&2
exit 2
EOF
chmod +x "$CASE2/bin/mysqldump"

cat > "$CASE2/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"
if [[ "${1:-}" == --exec=* ]]; then
  shift
fi
case "$1 $2" in
  "eval "*)
    echo "utf8mb4"
    exit 0
    ;;
  "db export")
    echo "mysqldump: Error: 'Access denied; you need the PROCESS privilege' when trying to dump tablespaces" >&2
    exit 2
    ;;
  *)
    exit 0
    ;;
esac
EOF
chmod +x "$CASE2/bin/wp"

OUT2=$(
  export PATH="$CASE2/bin:$PATH"
  export STUB_LOG="$CASE2/stub.log"
  export NFD_DEPLOY_COMMAND="deploy_db"
  export NFD_DEPLOY_STARTED_AT="1700000002"

  # shellcheck source=/dev/null
  set -- deploy_db tok "$CASE2/prod" "$CASE2/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
  source "$STAGING_SCRIPT"
  set +e
  trap - EXIT

  DB_HOST="localhost"
  DB_NAME="testdb"
  DB_USER="testuser"
  DB_PASS="testpass"
  DB_PREFIX="wp_"
  PRODUCTION_TABLES="wp_options,wp_posts"
  LOG_FILE="$CASE2/prod/nfd-private/nfd-staging.log"

  drop_views_and_tables() { echo "drop_views_and_tables $*" >> "$STUB_LOG"; }
  resync_cached_options() { echo "resync_cached_options" >> "$STUB_LOG"; }
  release_staging_lock() { echo "release_staging_lock" >> "$STUB_LOG"; }

  deploy_db
)
RC2=$?
LOG2="$(cat "$CASE2/prod/nfd-private/nfd-staging.log" 2>/dev/null || true)"
STUB2="$(cat "$CASE2/stub.log")"
RESULT2="$(cat "$CASE2/prod/nfd-private/nfd-staging-deploy-result.json" 2>/dev/null || true)"
OP_FAILED_COUNT2=$(printf '%s\n' "$LOG2" | grep -c '\[ERROR\] \[operation_failed\]' || true)
LEFTOVER_BACKUPS2=$(find "$CASE2/prod/nfd-private" -name 'db_backup_before_deploy_*' 2>/dev/null | wc -l | tr -d '[:space:]')

assert_eq "1" "$RC2" "deploy_db exits 1 when backup fails"
assert_contains "$OUT2" "Production backup failed or is unreadable; aborting before any change to production." "stdout reports backup failure"
assert_not_contains "$OUT2" "Unable to import database" "stdout does not emit duplicate Unable to import database error"
assert_eq "1" "$OP_FAILED_COUNT2" "log contains exactly one operation_failed entry"
assert_not_contains "$LOG2" "Unable to import database" "log does not contain duplicate Unable to import database error"
assert_contains "$LOG2" "status=2" "log records backup exit status"
assert_contains "$LOG2" "PROCESS privilege" "log records captured dump stderr"
assert_contains "$RESULT2" "Production backup failed or is unreadable; aborting before any change to production." "deploy result JSON preserves the real backup error"
assert_not_contains "$RESULT2" "Unable to import database" "deploy result JSON is not overwritten by _on_exit"
assert_not_contains "$STUB2" "drop_views_and_tables" "production tables are not touched when backup fails"
assert_eq "0" "$LEFTOVER_BACKUPS2" "failed backup archive is removed"

# --- Test 3: Header-only backup (exits 0, no CREATE TABLE) fails cleanly with diagnostics ---
echo "== deploy_db rejects header-only backup without touching production =="
CASE3="$TMP_ROOT/case3"
setup_sandbox "$CASE3"

cat > "$CASE3/bin/mysqldump" <<'EOF'
#!/usr/bin/env bash
echo "mysqldump $*" >> "$STUB_LOG"
printf -- "-- MySQL dump 10.13\n-- Host: localhost    Database: testdb\n"
exit 0
EOF
chmod +x "$CASE3/bin/mysqldump"

cat > "$CASE3/bin/wp" <<'EOF'
#!/usr/bin/env bash
if [[ "${1:-}" == --exec=* ]]; then
  shift
fi
case "$1 $2" in
  "eval "*) echo "utf8mb4"; exit 0 ;;
  *) exit 0 ;;
esac
EOF
chmod +x "$CASE3/bin/wp"

OUT3=$(
  export PATH="$CASE3/bin:$PATH"
  export STUB_LOG="$CASE3/stub.log"
  export NFD_DEPLOY_COMMAND="deploy_db"
  export NFD_DEPLOY_STARTED_AT="1700000003"

  # shellcheck source=/dev/null
  set -- deploy_db tok "$CASE3/prod" "$CASE3/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
  source "$STAGING_SCRIPT"
  set +e
  trap - EXIT

  DB_HOST="localhost"
  DB_NAME="testdb"
  DB_USER="testuser"
  DB_PASS="testpass"
  DB_PREFIX="wp_"
  PRODUCTION_TABLES="wp_options"
  LOG_FILE="$CASE3/prod/nfd-private/nfd-staging.log"

  drop_views_and_tables() { echo "drop_views_and_tables $*" >> "$STUB_LOG"; }
  resync_cached_options() { echo "resync_cached_options" >> "$STUB_LOG"; }
  release_staging_lock() { echo "release_staging_lock" >> "$STUB_LOG"; }

  deploy_db
)
RC3=$?
LOG3="$(cat "$CASE3/prod/nfd-private/nfd-staging.log" 2>/dev/null || true)"
STUB3="$(cat "$CASE3/stub.log")"
RESULT3="$(cat "$CASE3/prod/nfd-private/nfd-staging-deploy-result.json" 2>/dev/null || true)"

assert_eq "1" "$RC3" "deploy_db exits 1 on header-only backup"
assert_contains "$LOG3" "status=0" "log shows status=0 for header-only backup"
assert_contains "$LOG3" "has_table=0" "log shows has_table=0 for header-only backup"
assert_not_contains "$LOG3" "Unable to import database" "no duplicate Unable to import database on header-only failure"
assert_not_contains "$STUB3" "drop_views_and_tables" "production tables are not dropped on header-only backup"
assert_contains "$RESULT3" "Production backup failed or is unreadable" "deploy result JSON keeps backup failure message"

# --- Test 4: Preflight must not touch production; later failures must roll back. ---
echo "== deploy_db rolls back only after production changes start =="
CASE4="$TMP_ROOT/case4"
setup_sandbox "$CASE4"

cat > "$CASE4/bin/mysqldump" <<'EOF'
#!/usr/bin/env bash
echo "mysqldump $*" >> "$STUB_LOG"
printf -- "-- MySQL dump\nDROP TABLE IF EXISTS \`wp_options\`;\nCREATE TABLE \`wp_options\` (id INT);\n"
exit 0
EOF
chmod +x "$CASE4/bin/mysqldump"

cat > "$CASE4/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"
if [[ "${1:-}" == --exec=* ]]; then
  shift
fi
case "$1 $2" in
  "eval "*) echo "utf8mb4"; exit 0 ;;
  "db tables") echo "st_options"; exit 0 ;;
  "db import") cat >/dev/null; exit 0 ;;
  *) exit 0 ;;
esac
EOF
chmod +x "$CASE4/bin/wp"

deploy_failure_case() (
  local failure="$1"
  export PATH="$CASE4/bin:$PATH"
  export STUB_LOG="$CASE4/stub.log"
  export NFD_DEPLOY_COMMAND="deploy_db"
  export NFD_DEPLOY_STARTED_AT="1700000004"

  # shellcheck source=/dev/null
  set -- deploy_db tok "$CASE4/prod" "$CASE4/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
  source "$STAGING_SCRIPT"
  set +e
  trap - EXIT

  DB_HOST="localhost"
  DB_NAME="testdb"
  DB_USER="testuser"
  DB_PASS="testpass"
  DB_PREFIX="wp_"
  PRODUCTION_TABLES="wp_options"
  LOG_FILE="$CASE4/prod/nfd-private/nfd-staging.log"

  drop_views_and_tables() { echo "drop_views_and_tables $*" >> "$STUB_LOG"; }
  dump_schema_only() {
    [ "$failure" != "export" ] || return 1
    printf 'CREATE TABLE `st_options` (id INT);\n' > "$1"
  }
  _nfd_reserved_constraint_names() { [ "$failure" != "lookup" ]; }
  copy_table_data_server_side() { return 1; }
  resync_cached_options() { echo "resync_cached_options" >> "$STUB_LOG"; }
  release_staging_lock() { echo "release_staging_lock" >> "$STUB_LOG"; }

  deploy_db
)
OUT4=$(deploy_failure_case export)
assert_contains "$OUT4" "Unable to export database from staging." "schema export failure is reported"
assert_not_contains "$(cat "$CASE4/stub.log")" "drop_views_and_tables" "failed export preserves production"

OUT4=$(deploy_failure_case lookup)
STUB4="$(cat "$CASE4/stub.log")"
assert_contains "$OUT4" "Unable to normalize constraint names." "constraint lookup failure aborts deploy"
assert_not_contains "$STUB4" "drop_views_and_tables" "lookup failure leaves production intact"
assert_not_contains "$STUB4" "DELETE FROM" "lookup failure leaves staging options intact"
assert_not_contains "$STUB4" "db import" "no import or rollback before production changes"
assert_eq "0" "$(find "$CASE4/prod/nfd-private" -name 'db_backup_before_deploy_*' | wc -l | tr -d ' ')" "unused preflight backup removed"
: > "$CASE4/stub.log"
: > "$CASE4/prod/nfd-private/nfd-staging.log"

OUT4=$(deploy_failure_case copy)
RC4=$?
LOG4="$(cat "$CASE4/prod/nfd-private/nfd-staging.log" 2>/dev/null || true)"
STUB4="$(cat "$CASE4/stub.log")"
RESULT4="$(cat "$CASE4/prod/nfd-private/nfd-staging-deploy-result.json" 2>/dev/null || true)"
OP_FAILED_COUNT4=$(printf '%s\n' "$LOG4" | grep -c '\[ERROR\] \[operation_failed\]' || true)

assert_eq "1" "$RC4" "deploy_db exits 1 when row copy fails"
assert_contains "$LOG4" "Triggering rollback from backup due to failure." "rollback is triggered on later failure"
assert_contains "$LOG4" "Database restored successfully from backup." "rollback restores from backup"
assert_contains "$OUT4" "Unable to copy staging table data into production." "stdout reports actual copy failure"
assert_not_contains "$OUT4" "Unable to import database" "stdout does not emit duplicate Unable to import database"
assert_eq "1" "$OP_FAILED_COUNT4" "log has exactly one operation_failed entry on later failure"
assert_contains "$RESULT4" "Unable to copy staging table data into production." "deploy result JSON preserves actual failure message"
assert_not_contains "$RESULT4" "Unable to import database" "deploy result JSON is not overwritten by _on_exit"
assert_contains "$STUB4" "resync_cached_options" "cleanup resyncs cached options on failure exit"

# --- Test 5: Fallback to wp db export when mysqldump/mariadb-dump is unavailable ---
echo "== deploy_db falls back to wp db export when _nfd_dump_bin is empty =="
CASE5="$TMP_ROOT/case5"
setup_sandbox "$CASE5"

cat > "$CASE5/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"
if [[ "${1:-}" == --exec=* ]]; then
  shift
fi
case "$1 $2" in
  "db export")
    echo "wp db export: Access denied for user" >&2
    exit 1
    ;;
  *)
    exit 0
    ;;
esac
EOF
chmod +x "$CASE5/bin/wp"

OUT5=$(
  export PATH="$CASE5/bin:$PATH"
  export STUB_LOG="$CASE5/stub.log"
  export NFD_DEPLOY_COMMAND="deploy_db"
  export NFD_DEPLOY_STARTED_AT="1700000005"

  # shellcheck source=/dev/null
  set -- deploy_db tok "$CASE5/prod" "$CASE5/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
  source "$STAGING_SCRIPT"
  set +e
  trap - EXIT

  DB_HOST="localhost"
  DB_NAME="testdb"
  DB_USER="testuser"
  DB_PASS="testpass"
  DB_PREFIX="wp_"
  PRODUCTION_TABLES="wp_options"
  LOG_FILE="$CASE5/prod/nfd-private/nfd-staging.log"

  _nfd_dump_bin() { printf ''; }
  drop_views_and_tables() { echo "drop_views_and_tables $*" >> "$STUB_LOG"; }
  resync_cached_options() { echo "resync_cached_options" >> "$STUB_LOG"; }
  release_staging_lock() { echo "release_staging_lock" >> "$STUB_LOG"; }

  deploy_db
)
RC5=$?
LOG5="$(cat "$CASE5/prod/nfd-private/nfd-staging.log" 2>/dev/null || true)"
STUB5="$(cat "$CASE5/stub.log")"

assert_eq "1" "$RC5" "fallback path exits 1 when wp db export fails"
assert_contains "$STUB5" "db export -" "fallback path invokes wp db export -"
assert_contains "$LOG5" "Access denied for user" "fallback path logs wp db export stderr"
assert_not_contains "$LOG5" "Unable to import database" "fallback failure does not emit duplicate Unable to import database"

# --- Test 6: Unexpected exit after backup still triggers _on_exit rollback ---
echo "== deploy_db unexpected exit still rolls back via _on_exit =="
CASE6="$TMP_ROOT/case6"
setup_sandbox "$CASE6"

cat > "$CASE6/bin/mysqldump" <<'EOF'
#!/usr/bin/env bash
printf -- "-- MySQL dump\nDROP TABLE IF EXISTS \`wp_options\`;\nCREATE TABLE \`wp_options\` (id INT);\n"
exit 0
EOF
chmod +x "$CASE6/bin/mysqldump"

cat > "$CASE6/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"
if [[ "${1:-}" == --exec=* ]]; then
  shift
fi
case "$1 $2" in
  "eval "*) echo "utf8mb4"; exit 0 ;;
  "db tables") echo "st_options"; exit 0 ;;
  "db import") cat >/dev/null; exit 0 ;;
  *) exit 0 ;;
esac
EOF
chmod +x "$CASE6/bin/wp"

OUT6=$(
  export PATH="$CASE6/bin:$PATH"
  export STUB_LOG="$CASE6/stub.log"
  export NFD_DEPLOY_COMMAND="deploy_db"
  export NFD_DEPLOY_STARTED_AT="1700000006"

  # shellcheck source=/dev/null
  set -- deploy_db tok "$CASE6/prod" "$CASE6/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
  source "$STAGING_SCRIPT"
  set +e
  trap - EXIT

  DB_HOST="localhost"
  DB_NAME="testdb"
  DB_USER="testuser"
  DB_PASS="testpass"
  DB_PREFIX="wp_"
  PRODUCTION_TABLES="wp_options"
  LOG_FILE="$CASE6/prod/nfd-private/nfd-staging.log"

  dump_schema_only() { printf 'CREATE TABLE `st_options` (id INT);\n' > "$1"; }
  drop_views_and_tables() { exit 1; }
  resync_cached_options() { echo "resync_cached_options" >> "$STUB_LOG"; }
  release_staging_lock() { echo "release_staging_lock" >> "$STUB_LOG"; }

  deploy_db
)
RC6=$?
LOG6="$(cat "$CASE6/prod/nfd-private/nfd-staging.log" 2>/dev/null || true)"
STUB6="$(cat "$CASE6/stub.log")"
RESULT6="$(cat "$CASE6/prod/nfd-private/nfd-staging-deploy-result.json" 2>/dev/null || true)"

assert_eq "1" "$RC6" "unexpected exit returns 1"
assert_contains "$LOG6" "Unexpected exit (code 1), performing rollback." "_on_exit logs unexpected exit rollback"
assert_contains "$LOG6" "Database restored successfully from backup." "_on_exit restores backup"
assert_contains "$OUT6" "Unable to import database" "_on_exit reports generic error on unexpected exit"
assert_contains "$RESULT6" "Unable to import database" "deploy result JSON records generic error on unexpected exit"
assert_contains "$STUB6" "resync_cached_options" "_on_exit resyncs cached options"

echo ""
echo "-----------------------------------------"
echo "deploy-db tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
