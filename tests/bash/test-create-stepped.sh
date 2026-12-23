#!/usr/bin/env bash
#
# Unit tests for the stepped staging-create bash verbs in lib/.staging:
#   - create_staging_setup
#   - create_staging_db
#   - create_staging_finalize
#   - create_staging_cleanup
#
# Sources lib/.staging directly and stubs wp/mysql/mysqldump + helper functions where needed so no
# live WordPress or MySQL server is required. Portable across macOS bash 3.2 and Linux bash 4+.
#
# Run: bash tests/bash/test-create-stepped.sh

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

assert_dir_exists() {
  if [ -d "$1" ]; then
    ok "$2"
  else
    fail "$2" "expected directory [$1] to exist"
  fi
}

TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TMP_ROOT"' EXIT

# Build a fresh isolated fixture (production dir, stubbed wp/mysql, sourced lib/.staging).
run_in_sandbox() {
  local case_dir="$TMP_ROOT/$1"
  local callback="$2"
  mkdir -p "$case_dir/prod/wp-content/uploads" \
           "$case_dir/prod/wp-content/themes" \
           "$case_dir/prod/wp-content/plugins" \
           "$case_dir/prod/nfd-private/copy-create" \
           "$case_dir/bin"

  printf '<?php // Silence is golden.' > "$case_dir/prod/wp-content/index.php"
  cat > "$case_dir/prod/wp-config.php" <<'EOF'
<?php
define( 'DB_NAME', 'test_db' );
define( 'DB_USER', 'test_user' );
define( 'DB_PASSWORD', 'test_pass' );
define( 'DB_HOST', 'localhost' );
$table_prefix = 'wp_abc_';
EOF

  # Stub `wp` binary that records every call and simulates core/config/option/db/rewrite behavior.
  cat > "$case_dir/bin/wp" <<'EOF'
#!/usr/bin/env bash
echo "wp $*" >> "$STUB_LOG"

# Extract --path=<dir> if provided.
wp_path="$PWD"
for arg in "$@"; do
  case "$arg" in
    --path=*) wp_path="${arg#--path=}" ;;
  esac
done

case "$1 $2" in
  "core version")
    echo "6.7.2"
    exit 0
    ;;
  "core download")
    mkdir -p "$wp_path/wp-includes"
    touch "$wp_path/index.php"
    exit 0
    ;;
  "core config")
    prefix="st_abc_"
    for arg in "$@"; do
      case "$arg" in
        --dbprefix=*) prefix="${arg#--dbprefix=}" ;;
      esac
    done
    cat > "$wp_path/wp-config.php" <<WPCONF
<?php
define( 'DB_NAME', 'test_db' );
define( 'DB_USER', 'test_user' );
define( 'DB_PASSWORD', 'test_pass' );
define( 'DB_HOST', 'localhost' );
\$table_prefix = '${prefix}';
WPCONF
    exit 0
    ;;
  "db import")
    cat "$3" >> "$STUB_LOG"
    exit 0
    ;;
  "db query")
    case "${3:-}" in
      *"information_schema.TABLE_CONSTRAINTS"*)
        echo "staging_wp_abc_options_chk_1"
        exit 0
        ;;
      *"information_schema.views"*)
        echo "st_abc_custom_view"
        exit 0
        ;;
      *"information_schema.tables"*)
        echo "st_abc_options"
        echo "st_abc_posts"
        exit 0
        ;;
    esac
    exit 0
    ;;
  "option pluck")
    if [ "${3:-}" = "staging_config" ] && [ "${4:-}" = "staging_prefix" ] && [ -f "$STUB_CONFIG_PREFIX_FILE" ]; then
      cat "$STUB_CONFIG_PREFIX_FILE"
    fi
    exit 0
    ;;
  "option get")
    if [ "${3:-}" = "staging_config" ]; then
      echo '{"production_dir":"'"$PRODUCTION_DIR"'","staging_dir":"'"$STAGING_DIR"'"}'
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

  # Stub `mysql` binary that logs queries and returns fake staging tables for SHOW TABLES LIKE.
  cat > "$case_dir/bin/mysql" <<'EOF'
#!/usr/bin/env bash
echo "mysql $*" >> "$STUB_LOG"
for arg in "$@"; do
  case "$arg" in
    "SHOW TABLES LIKE "*)
      echo "Tables_in_test_db"
      echo "st_abc_options"
      echo "st_abc_posts"
      exit 0
      ;;
  esac
done
exit 0
EOF
  chmod +x "$case_dir/bin/mysql"

  (
    export PATH="$case_dir/bin:$PATH"
    export STUB_LOG="$case_dir/stub.log"
    export STUB_CONFIG_PREFIX_FILE="$case_dir/config_prefix"
    : > "$STUB_LOG"

    # shellcheck source=/dev/null
    set -- create_staging_setup tok "$case_dir/prod" "$case_dir/prod/staging/4242" "https://example.test" "https://example.test/staging/4242" 1 bh bh BH
    source "$STAGING_SCRIPT"

    DB_NAME="test_db"
    DB_USER="test_user"
    DB_PASS="test_pass"
    DB_HOST="localhost"
    DB_PREFIX="wp_abc_"
    PRODUCTION_TABLES="wp_abc_options,wp_abc_posts"
    NFD_STAGING_ENV="production"
    LOG_FILE="$case_dir/staging.log"

    # Stub compat transient channel (tested separately in test-staging-lock.sh).
    legacy_lock_held() { return 1; }
    legacy_lock_announce() { :; }
    legacy_lock_withdraw() { :; }
    resync_cached_options() { :; }

    # Override heavy DB helpers with lightweight recording stubs so bash tests stay unit-level.
    dump_schema_only() {
      echo "dump_schema_only $*" >> "$STUB_LOG"
      printf 'CREATE TABLE `wp_abc_options` (id INT);\n' > "$1"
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
    # Stub wp() wrapper to call our fake wp directly.
    wp() {
      command wp "$@"
    }

    "$callback"
  )
}

echo "== create_staging_setup prepares staging dir, core (--skip-content), schema dump, wp-config, and keeps lock =="
setup_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  create_staging_setup "create_staging_setup" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "1" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
  echo "KEEP=$STAGING_LOCK_KEEP"
}
setup_out=$(run_in_sandbox setup_ok setup_case)
assert_contains "$setup_out" '"status":"success"' "create_staging_setup prints success JSON"
assert_contains "$setup_out" "KEEP=1" "create_staging_setup sets STAGING_LOCK_KEEP=1"
assert_dir_exists "$TMP_ROOT/setup_ok/prod/staging/4242/wp-content/uploads" "uploads dir created"
assert_dir_exists "$TMP_ROOT/setup_ok/prod/staging/4242/wp-content/themes" "themes dir created"
assert_dir_exists "$TMP_ROOT/setup_ok/prod/staging/4242/wp-content/plugins" "plugins dir created"
assert_file_exists "$TMP_ROOT/setup_ok/prod/staging/4242/wp-content/index.php" "wp-content/index.php copied"
assert_file_exists "$TMP_ROOT/setup_ok/prod/nfd-private/copy-create/.export-sql" "schema dump created inside nfd-private/copy-create"
assert_file_absent "$TMP_ROOT/setup_ok/prod/staging/4242/.export-sql" "schema dump not exposed in web-served staging dir"
assert_file_exists "$TMP_ROOT/setup_ok/prod/nfd-private/copy-create/setup-done" "setup-done marker written"
assert_eq "abcdef0123456789abcdef0123456789" "$(cat "$TMP_ROOT/setup_ok/prod/nfd-private/copy-create/setup-done")" "setup-done marker carries job lock token"
assert_file_exists "$TMP_ROOT/setup_ok/prod/staging/4242/wp-config.php" "wp-config.php created"
assert_file_exists "$TMP_ROOT/setup_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock kept after setup exit"
setup_log=$(cat "$TMP_ROOT/setup_ok/stub.log")
assert_contains "$setup_log" "core download --version=6.7.2 --force --skip-content" "core download passes --skip-content"
assert_contains "$setup_log" "--dbprefix=st_abc_" "wp core config receives equal-length staging prefix"
assert_contains "$setup_log" "--force --skip-themes" "wp core config passes --force for safe retry"

echo "== create_staging_db rewrites/imports schema, copies data/triggers, removes .export-sql, writes db-done, keeps lock =="
db_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR"
  printf '<?php\n$table_prefix = '\''st_abc_'\'';\n' > "$STAGING_DIR/wp-config.php"
  # Production already owns a staging-prefixed CHECK name (MySQL error 3822).
  printf 'CREATE TABLE `wp_abc_options` (data LONGTEXT, CONSTRAINT `staging_wp_abc_options_chk_1` CHECK (json_valid(`data`)));\n' > "$PRODUCTION_DIR/nfd-private/copy-create/.export-sql"
  create_staging_db "create_staging_db" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "1" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
  echo "KEEP=$STAGING_LOCK_KEEP"
}
db_out=$(run_in_sandbox db_ok db_case)
assert_contains "$db_out" '"status":"success"' "create_staging_db prints success JSON"
assert_contains "$db_out" "KEEP=1" "create_staging_db sets STAGING_LOCK_KEEP=1"
assert_file_absent "$TMP_ROOT/db_ok/prod/nfd-private/copy-create/.export-sql" "private .export-sql deleted after DB import"
assert_file_exists "$TMP_ROOT/db_ok/prod/nfd-private/copy-create/db-done" "db-done completion marker written"
assert_eq "abcdef0123456789abcdef0123456789" "$(cat "$TMP_ROOT/db_ok/prod/nfd-private/copy-create/db-done")" "db-done marker carries job lock token"
assert_file_exists "$TMP_ROOT/db_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock kept after db exit"
db_log=$(cat "$TMP_ROOT/db_ok/stub.log")
assert_contains "$db_log" 'CONSTRAINT `staging_wp_abc_options_chk_1_1` CHECK (json_valid(`data`))' "create renames the conflicting CHECK and keeps its expression"
assert_contains "$db_log" "copy_table_data_server_side" "server-side table copy ran"
assert_contains "$db_log" "copy_triggers" "trigger copy ran"
assert_contains "$db_log" "rename_prefixed_keys_to_staging" "prefixed key rename ran"

echo "== create_staging_db stops before import if the constraint lookup fails =="
lookup_failure_case() {
  wp() {
    case "${3:-}" in
      *"information_schema.TABLE_CONSTRAINTS"*) return 1 ;;
    esac
    command wp "$@"
  }
  db_case
}
lookup_out=$(run_in_sandbox lookup_failure lookup_failure_case || true)
assert_contains "$lookup_out" '"status":"error"' "failed lookup aborts create"
if grep -q 'wp db import' "$TMP_ROOT/lookup_failure/stub.log"; then
  fail "create must not import after a failed lookup"
else
  ok "create skipped import after a failed lookup"
fi
assert_contains "$(cat "$TMP_ROOT/lookup_failure/staging.log")" 'Unable to read existing constraint names' "failed lookup is logged"

echo "== create_staging_finalize configures staging, writes finalized marker, and releases lock =="
finalize_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR"
  printf '<?php\n$table_prefix = '\''st_abc_'\'';\n' > "$STAGING_DIR/wp-config.php"
  create_staging_finalize "create_staging_finalize" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "1" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
}
fin_out=$(run_in_sandbox fin_ok finalize_case)
assert_contains "$fin_out" '"status":"success"' "create_staging_finalize prints success JSON"
assert_contains "$fin_out" '"reload":"true"' "create_staging_finalize sets reload=true"
assert_file_exists "$TMP_ROOT/fin_ok/prod/nfd-private/copy-create/finalized" "finalized completion marker written"
assert_eq "abcdef0123456789abcdef0123456789" "$(cat "$TMP_ROOT/fin_ok/prod/nfd-private/copy-create/finalized")" "finalized marker carries job lock token"
assert_file_absent "$TMP_ROOT/fin_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock released after finalize"
fin_log=$(cat "$TMP_ROOT/fin_ok/stub.log")
assert_contains "$fin_log" "search_replace_paced" "paced search-replace ran"
assert_contains "$fin_log" "copy_staging_config_option" "staging_config imported to staging"
assert_contains "$fin_log" "nfd_coming_soon true" "coming soon enabled on staging"

echo "== create_staging_cleanup drops staging views/tables, clears options/dumps, removes partial dir, releases lock =="
cleanup_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  mkdir -p "$STAGING_DIR/wp-content/uploads"
  printf '<?php\n$table_prefix = '\''st_abc_'\'';\n' > "$STAGING_DIR/wp-config.php"
  touch "$PRODUCTION_DIR/nfd-private/copy-create/.export-sql"
  create_staging_cleanup "create_staging_cleanup" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "1" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
}
clean_out=$(run_in_sandbox clean_ok cleanup_case)
assert_contains "$clean_out" '"status":"success"' "create_staging_cleanup returns success JSON"
assert_file_absent "$TMP_ROOT/clean_ok/prod/staging/4242" "partial staging dir removed"
assert_file_absent "$TMP_ROOT/clean_ok/prod/nfd-private/copy-create/.export-sql" "private .export-sql removed"
assert_file_absent "$TMP_ROOT/clean_ok/prod/nfd-private/nfd-staging-command.lock" "staging lock released after cleanup"
clean_log=$(cat "$TMP_ROOT/clean_ok/stub.log")
assert_contains "$clean_log" "DROP VIEW IF EXISTS" "staging views dropped via wp db query"
assert_contains "$clean_log" "SET FOREIGN_KEY_CHECKS=0; DROP TABLE IF EXISTS" "staging tables dropped with FK checks disabled"
assert_contains "$clean_log" "option delete staging_config" "staging_config deleted"

echo "== create_staging_cleanup NEVER drops production tables or deletes traversal/non-staging dir =="
unsafe_cleanup_case() {
  lock_check "abcdef0123456789abcdef0123456789"
  # Point STAGING_DIR at a traversal path under <prod>/staging/.. and use DB_PREFIX as prefix.
  STAGING_DIR="$PRODUCTION_DIR/staging/.."
  create_staging_cleanup "create_staging_cleanup" "tok" "$PRODUCTION_DIR" "$STAGING_DIR" "$PRODUCTION_URL" "$STAGING_URL" "1" "bh" "bh" "BH" "abcdef0123456789abcdef0123456789"
}
unsafe_out=$(run_in_sandbox clean_guard unsafe_cleanup_case)
assert_contains "$unsafe_out" '"status":"success"' "guarded cleanup still completes cleanly"
assert_dir_exists "$TMP_ROOT/clean_guard/prod" "production dir untouched by traversal cleanup guard"
unsafe_log=$(cat "$TMP_ROOT/clean_guard/stub.log")
case "$unsafe_log" in
  *"DROP TABLE"*) fail "must not drop tables when prefix equals DB_PREFIX" "$unsafe_log" ;;
  *) ok "skipped DROP TABLE when prefix matches production DB_PREFIX" ;;
esac

echo ""
echo "-----------------------------------------"
echo "create-stepped tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
