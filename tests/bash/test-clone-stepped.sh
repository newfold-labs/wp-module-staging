#!/usr/bin/env bash
#
# Unit tests for the stepped staging-clone bash verbs in lib/.staging:
#   - clone_staging_setup
#   - clone_staging_db
#   - clone_staging_finalize
#   - clone_staging_cleanup
#
# Sources lib/.staging directly and stubs wp/helper functions so no live WordPress or MySQL server
# is required. Portable across macOS bash 3.2 and Linux bash 4+.
#
# Run: bash tests/bash/test-clone-stepped.sh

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

assert_file_exists() {
  if [ -f "$1" ]; then
    ok "$2"
  else
    fail "$2" "expected file [$1] to exist"
  fi
}

assert_file_absent() {
  if [ ! -e "$1" ]; then
    ok "$2"
  else
    fail "$2" "expected [$1] not to exist"
  fi
}

TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TMP_ROOT"' EXIT

run_in_sandbox() {
  local case_dir="$TMP_ROOT/$1"
  local callback="$2"
  mkdir -p "$case_dir/prod/wp-content/uploads" \
           "$case_dir/prod/wp-content/themes" \
           "$case_dir/prod/wp-content/plugins" \
           "$case_dir/prod/staging/4242/wp-content/uploads" \
           "$case_dir/prod/staging/4242/wp-content/themes" \
           "$case_dir/prod/staging/4242/wp-content/plugins" \
           "$case_dir/prod/nfd-private/copy-clone" \
           "$case_dir/bin"

  printf '<?php\n$table_prefix = '\''st_abc_'\'';\n' > "$case_dir/prod/staging/4242/wp-config.php"

  cat > "$case_dir/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"

case "$1 $2" in
  "core version")
    echo "6.7.2"
    exit 0
    ;;
  "db query")
    case "${3:-}" in
      *"information_schema.TABLE_CONSTRAINTS"*) echo "staging_wp_abc_options_chk_1" ;;
    esac
    exit 0
    ;;
  "db import")
    cat "$3" >> "$STUB_LOG"
    exit 0
    ;;
  "user meta")
    if [ "${3:-}" = "get" ]; then
      echo '{"tok":{"expiration":9999999999}}'
    fi
    exit 0
    ;;
  "eval "*)
    echo "# BEGIN WordPress"
    exit 0
    ;;
  *)
    exit 0
    ;;
esac
EOF
  chmod +x "$case_dir/bin/wp"

  (
    export PATH="$case_dir/bin:$PATH"
    export STUB_LOG="$case_dir/stub.log"
    : > "$STUB_LOG"

    # shellcheck source=/dev/null
    set -- clone_staging_setup tok "$case_dir/prod" "$case_dir/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 7 bh bh BH
    source "$STAGING_SCRIPT"

    DB_NAME="test_db"
    DB_USER="test_user"
    DB_PASS="test_pass"
    DB_HOST="localhost"
    DB_PREFIX="wp_abc_"
    PRODUCTION_TABLES="wp_abc_options,wp_abc_posts"
    NFD_STAGING_ENV="production"
    LOG_FILE="$case_dir/staging.log"

    legacy_lock_held() { return 1; }
    legacy_lock_announce() { :; }
    legacy_lock_withdraw() { :; }
    resync_cached_options() { :; }

    dump_schema_only() {
      echo "dump_schema_only $*" >> "$STUB_LOG"
      printf 'CREATE TABLE `wp_abc_options` (id INT);\n' > "$1"
      return 0
    }
    drop_views_and_tables() {
      echo "drop_views_and_tables $*" >> "$STUB_LOG"
      return 0
    }
    resolve_db_charset() {
      echo "utf8mb4"
    }
    copy_table_data_server_side() {
      echo "copy_table_data_server_side $*" >> "$STUB_LOG"
      return 0
    }
    copy_triggers() {
      echo "copy_triggers $*" >> "$STUB_LOG"
      return 0
    }
    rename_prefixed_keys_to_staging() {
      echo "rename_prefixed_keys_to_staging $*" >> "$STUB_LOG"
      return 0
    }
    search_replace_paced() {
      echo "search_replace_paced $*" >> "$STUB_LOG"
      return 0
    }
    copy_staging_config_option() {
      echo "copy_staging_config_option $*" >> "$STUB_LOG"
      return 0
    }
    sync_php_ai_client() {
      echo "sync_php_ai_client $*" >> "$STUB_LOG"
      return 0
    }
    finalize_new_content_dirs() {
      echo "finalize_new_content_dirs $*" >> "$STUB_LOG"
      for d in uploads themes plugins; do
        if [ -d "$1/wp-content/$d-new" ]; then
          mv "$1/wp-content/$d" "$1/wp-content/$d-old" 2>/dev/null || true
          mv "$1/wp-content/$d-new" "$1/wp-content/$d"
        fi
      done
      return 0
    }
    wp() {
      command wp "$@"
    }

    "$callback"
  )
}

echo "== clone_staging_setup sweeps stale -new, dumps schema, updates core (--skip-content), keeps lock =="
setup_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR/wp-content/uploads-new"
  touch "$STAGING_DIR/wp-content/uploads-new/stale.txt"
  clone_staging_setup "clone_staging_setup" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "7" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
  echo "KEEP=$STAGING_LOCK_KEEP"
}
setup_out=$(run_in_sandbox setup_ok setup_case)
assert_contains "$setup_out" '"status":"success"' "clone_staging_setup prints success JSON"
assert_contains "$setup_out" "KEEP=1" "clone_staging_setup sets STAGING_LOCK_KEEP=1"
assert_file_absent "$TMP_ROOT/setup_ok/prod/staging/4242/wp-content/uploads-new" "stale uploads-new swept"
assert_file_exists "$TMP_ROOT/setup_ok/prod/nfd-private/copy-clone/.export-sql" "schema dump created inside nfd-private/copy-clone"
assert_file_absent "$TMP_ROOT/setup_ok/prod/staging/4242/.export-sql" "schema dump not exposed in web-served staging dir"
assert_file_exists "$TMP_ROOT/setup_ok/prod/nfd-private/copy-clone/setup-done" "setup-done marker written"
assert_eq "abcdef0123456789abcdef0123456789" "$(cat "$TMP_ROOT/setup_ok/prod/nfd-private/copy-clone/setup-done")" "setup-done marker carries job token"
assert_file_exists "$TMP_ROOT/setup_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock kept after setup"
setup_log=$(cat "$TMP_ROOT/setup_ok/stub.log")
assert_contains "$setup_log" "core download --version=6.7.2 --force --path=" "core download targets staging dir"
assert_contains "$setup_log" "--skip-content" "core download passes --skip-content"

echo "== clone_staging_db preserves sessions, drops/imports schema, copies data/triggers, removes dump, writes db-done, keeps lock =="
db_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  printf 'CREATE TABLE `wp_abc_options` (data LONGTEXT, CONSTRAINT `staging_wp_abc_options_chk_1` CHECK (json_valid(`data`)));\n' > "$PRODUCTION_DIR/nfd-private/copy-clone/.export-sql"
  clone_staging_db "clone_staging_db" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "7" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
  echo "KEEP=$STAGING_LOCK_KEEP"
}
db_out=$(run_in_sandbox db_ok db_case)
assert_contains "$db_out" '"status":"success"' "clone_staging_db prints success JSON"
assert_contains "$db_out" "KEEP=1" "clone_staging_db sets STAGING_LOCK_KEEP=1"
assert_file_absent "$TMP_ROOT/db_ok/prod/nfd-private/copy-clone/.export-sql" "private .export-sql deleted"
assert_file_exists "$TMP_ROOT/db_ok/prod/nfd-private/copy-clone/db-done" "db-done marker written"
assert_eq "abcdef0123456789abcdef0123456789" "$(cat "$TMP_ROOT/db_ok/prod/nfd-private/copy-clone/db-done")" "db-done marker carries job token"
assert_file_exists "$TMP_ROOT/db_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock kept after db"
db_log=$(cat "$TMP_ROOT/db_ok/stub.log")
assert_contains "$db_log" "user meta get 7 session_tokens" "session tokens read before drop"
assert_contains "$db_log" "drop_views_and_tables" "existing staging tables dropped"
assert_contains "$db_log" 'CONSTRAINT `staging_wp_abc_options_chk_1_1` CHECK (json_valid(`data`))' "clone renames the conflicting CHECK and keeps its expression"
assert_contains "$db_log" "copy_table_data_server_side" "server-side table copy ran"
assert_contains "$db_log" "copy_triggers" "triggers copied"
assert_contains "$db_log" "rename_prefixed_keys_to_staging" "prefixed keys renamed"
assert_contains "$db_log" "user meta update 7 session_tokens" "session tokens restored"

echo "== failed constraint lookup preserves existing staging in both clone flows =="
lookup_failure_case() {
  _nfd_reserved_constraint_names() { echo "partial_result"; return 1; }
  if [ "$flow" = "clone" ]; then
    clone
  else
    db_case
  fi
}
for flow in clone clone_staging_db; do
  lookup_out=$(run_in_sandbox "$flow" lookup_failure_case || true)
  assert_contains "$lookup_out" '"status":"error"' "$flow stops on lookup failure"
  assert_file_exists "$TMP_ROOT/$flow/prod/staging/4242/wp-config.php" "$flow preserves staging files"
  assert_file_absent "$TMP_ROOT/$flow/prod/staging/4242/.export-sql" "$flow removes staging dump"
  assert_file_absent "$TMP_ROOT/$flow/prod/nfd-private/copy-clone/.export-sql" "$flow removes private dump"
  if grep -Eq 'drop_views_and_tables|wp db import|option delete' "$TMP_ROOT/$flow/stub.log"; then
    fail "$flow changed staging after a failed lookup"
  else
    ok "$flow left staging tables and options alone"
  fi
done

echo "== clone_staging_finalize promotes -new, writes marker, releases lock, discards -old =="
finalize_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR/wp-content/uploads-new"
  printf 'fresh-content' > "$STAGING_DIR/wp-content/uploads-new/fresh.txt"
  clone_staging_finalize "clone_staging_finalize" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "7" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
}
fin_out=$(run_in_sandbox fin_ok finalize_case)
assert_contains "$fin_out" '"status":"success"' "clone_staging_finalize prints success JSON"
assert_file_exists "$TMP_ROOT/fin_ok/prod/staging/4242/wp-content/uploads/fresh.txt" "uploads-new promoted to uploads"
assert_file_absent "$TMP_ROOT/fin_ok/prod/staging/4242/wp-content/uploads-old" "uploads-old aside discarded"
assert_file_exists "$TMP_ROOT/fin_ok/prod/nfd-private/copy-clone/finalized" "finalized completion marker written"
assert_eq "abcdef0123456789abcdef0123456789" "$(cat "$TMP_ROOT/fin_ok/prod/nfd-private/copy-clone/finalized")" "finalized marker carries job token"
assert_file_absent "$TMP_ROOT/fin_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock released after finalize"
fin_log=$(cat "$TMP_ROOT/fin_ok/stub.log")
assert_contains "$fin_log" "search_replace_paced" "paced search-replace ran"
assert_contains "$fin_log" "copy_staging_config_option" "staging_config imported"
assert_contains "$fin_log" "finalize_new_content_dirs" "atomic content swap ran on staging"

echo "== clone_staging_db failure removes private .export-sql and -new dirs =="
db_fail_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR/wp-content/uploads-new"
  touch "$STAGING_DIR/wp-content/uploads-new/partial.txt"
  printf 'CREATE TABLE `wp_abc_options` (id INT);\n' > "$PRODUCTION_DIR/nfd-private/copy-clone/.export-sql"
  copy_table_data_server_side() { return 1; }
  clone_staging_db "clone_staging_db" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "7" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
}
db_fail_out=$(run_in_sandbox db_fail db_fail_case || true)
assert_contains "$db_fail_out" '"status":"error"' "clone_staging_db failure prints error JSON"
assert_file_absent "$TMP_ROOT/db_fail/prod/nfd-private/copy-clone/.export-sql" "private .export-sql cleaned on DB failure"
assert_file_absent "$TMP_ROOT/db_fail/prod/staging/4242/wp-content/uploads-new" "uploads-new cleaned on DB failure"
assert_file_absent "$TMP_ROOT/db_fail/prod/nfd-private/copy-clone/db-done" "db-done not written on DB failure"

echo "== clone_staging_cleanup sweeps -new and .export-sql without deleting staging dir, releases lock =="
cleanup_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR/wp-content/uploads-new"
  touch "$STAGING_DIR/wp-content/uploads-new/partial.txt" "$PRODUCTION_DIR/nfd-private/copy-clone/.export-sql" "$STAGING_DIR/.export-sql"
  clone_staging_cleanup "clone_staging_cleanup" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "7" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
}
clean_out=$(run_in_sandbox clean_ok cleanup_case)
assert_contains "$clean_out" '"status":"success"' "clone_staging_cleanup prints success JSON"
assert_file_absent "$TMP_ROOT/clean_ok/prod/staging/4242/wp-content/uploads-new" "partial uploads-new removed"
assert_file_absent "$TMP_ROOT/clean_ok/prod/nfd-private/copy-clone/.export-sql" "private .export-sql removed"
assert_file_absent "$TMP_ROOT/clean_ok/prod/staging/4242/.export-sql" "legacy .export-sql removed"
assert_file_exists "$TMP_ROOT/clean_ok/prod/staging/4242/wp-config.php" "existing staging site preserved"
assert_file_absent "$TMP_ROOT/clean_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock released"

echo ""
echo "-----------------------------------------"
echo "clone-stepped tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
