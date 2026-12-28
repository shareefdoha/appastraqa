#!/usr/bin/env bash
# Run the end-to-end browser tests.
#
# The app is copied to a temporary folder and served from there with PHP's built-in
# server, so this never touches storage/config.php or any data of a real installation.
# The database named by KNZ_TEST_DB_NAME is WIPED (all knz_ tables) on every run; its
# name must contain "test".
#
#   KNZ_TEST_DB_HOST (127.0.0.1)  KNZ_TEST_DB_NAME (knz_test)
#   KNZ_TEST_DB_USER (root)       KNZ_TEST_DB_PASS (empty)      KNZ_TEST_PORT (8099)
set -euo pipefail

export KNZ_TEST_DB_HOST="${KNZ_TEST_DB_HOST:-127.0.0.1}"
export KNZ_TEST_DB_NAME="${KNZ_TEST_DB_NAME:-knz_test}"
export KNZ_TEST_DB_USER="${KNZ_TEST_DB_USER:-root}"
export KNZ_TEST_DB_PASS="${KNZ_TEST_DB_PASS:-}"
PORT="${KNZ_TEST_PORT:-8099}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"

case "$KNZ_TEST_DB_NAME" in
  *test*) ;;
  *) echo "Refusing to run: KNZ_TEST_DB_NAME must contain \"test\"." >&2; exit 2 ;;
esac
for tool in php node tar; do
  command -v "$tool" >/dev/null || { echo "Missing required tool: $tool" >&2; exit 2; }
done

WORK="$(mktemp -d)"
SERVER_PID=""
cleanup() {
  [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true
  chmod -R u+w "$WORK" 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

# A clean copy of the app: no Git data, no tests, no installed state or live files.
tar -C "$ROOT" --exclude=./.git --exclude=./.github --exclude=./tests \
    --exclude=./storage/config.php --exclude=./storage/installed.lock --exclude=./storage/schema.version \
    --exclude=./storage/datasheets --exclude=./uploads \
    -cf - . | tar -C "$WORK" -xf -

php "$ROOT/tests/db.php" reset

php -S "127.0.0.1:$PORT" -t "$WORK" >"$WORK/server.log" 2>&1 &
SERVER_PID=$!
ready=0
for _ in $(seq 1 50); do
  if php -r "exit(@fsockopen('127.0.0.1', $PORT) ? 0 : 1);" 2>/dev/null; then ready=1; break; fi
  sleep 0.2
done
if [ "$ready" -ne 1 ]; then
  echo "PHP test server failed to start on 127.0.0.1:$PORT" >&2
  cat "$WORK/server.log" >&2 || true
  exit 1
fi

status=0
KNZ_URL="http://127.0.0.1:$PORT/" KNZ_WORK="$WORK" node "$ROOT/tests/e2e.js" || status=$?
if [ "$status" -ne 0 ]; then
  echo "--- PHP errors from the test server ---"
  grep -iE 'fatal|warning|notice|deprecated|KNZ ' "$WORK/server.log" | tail -20 || true
fi
exit "$status"
