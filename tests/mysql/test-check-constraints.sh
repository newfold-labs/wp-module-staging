#!/usr/bin/env bash
# Run as a non-root user with MySQL 8.0.16+ server and client binaries on PATH.
# Use a disposable server, never the caller's configured database.
set -e
repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
set -- compat_check token /unused/prod /unused/stage http://p.test http://s.test 0 id slug name
source "$repo/lib/.staging"
trap - EXIT

work=$(mktemp -d /tmp/nfd-check.XXXXXXXX)
LOG_FILE="$work/staging.log"
server_pid=""
cleanup_mysql() {
  if [ -n "$server_pid" ]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" || true
  fi
  rm -rf "$work"
}
trap cleanup_mysql EXIT

server=(mysqld --no-defaults --datadir="$work/data" --skip-networking --mysqlx=OFF
        --socket="$work/mysql.sock" --pid-file="$work/mysql.pid" --secure-file-priv=NULL)
client=(--no-defaults --protocol=socket --socket="$work/mysql.sock" --user=root)
"${server[@]}" --initialize-insecure
"${server[@]}" >"$work/server.log" 2>&1 &
server_pid=$!
for ((i=0; i<100; i++)); do
  if mysql "${client[@]}" -e 'SELECT 1' >/dev/null 2>&1; then break; fi
  if ! kill -0 "$server_pid" 2>/dev/null; then cat "$work/server.log" >&2; exit 1; fi
  sleep 0.2
done

mysql "${client[@]}" -e 'CREATE DATABASE staging_test'
sql() { mysql "${client[@]}" --batch --skip-column-names staging_test "$@"; }
# Only adapt the WP-CLI transport; run the module's actual metadata query.
wp() {
  [ "$1 $2" = "db query" ] || return 1
  sql -e "$3"
}
sql -e 'CREATE TABLE wp_views (data LONGTEXT, CONSTRAINT staging_wp_views_chk_1 CHECK (json_valid(data)))'
dump="$work/schema.sql"
mysqldump "${client[@]}" --no-data --skip-triggers staging_test wp_views > "$dump"
rewrite_dump_prefixes "$dump" wp_ st_ staging_ 1 wp_views

# Negative control: the prefix rewrite alone must reproduce the reported MySQL error.
if sql < "$dump" 2>"$work/import.err" || ! grep -q 'ERROR 3822' "$work/import.err"; then
  cat "$work/import.err" >&2
  echo "Expected a duplicate CHECK constraint before normalization" >&2
  exit 1
fi
normalize_fk_names "$dump" test staging_ "$PRODUCTION_DIR"
sql < "$dump"
sql -e "INSERT INTO st_views VALUES ('{}')"
if sql -e "INSERT INTO st_views VALUES ('invalid')" 2>"$work/check.err" || ! grep -q 'ERROR 3819' "$work/check.err"; then
  cat "$work/check.err" >&2
  echo "Expected the copied JSON check to reject invalid data" >&2
  exit 1
fi
echo "PASS: MySQL rejected the duplicate, imported the renamed CHECK and enforced it."
