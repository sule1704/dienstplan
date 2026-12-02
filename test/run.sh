#!/usr/bin/env bash
# Startet PHP-Server + headless Chrome in einem frischen Temp-Ordner und führt test/fulltest.py aus.
# Voraussetzungen: php, google-chrome, python3 mit "websocket-client" (pip install websocket-client).
# Die echten Daten (../users.json, ../dienstplan2027_data.json) werden NICHT berührt.
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(dirname "$HERE")"
WORK="$(mktemp -d /tmp/dienstplan-test.XXXXXX)"
PHP_PORT=8820; CHROME_PORT=9360
mkdir -p "$WORK/data" "$WORK/shots"

DIENSTPLAN_DATA="$WORK/data/plan.json" DIENSTPLAN_USERS="$WORK/data/users.json" \
  php -S 127.0.0.1:$PHP_PORT -t "$ROOT" >"$WORK/php.log" 2>&1 &
PHP_PID=$!
google-chrome --headless=new --remote-debugging-port=$CHROME_PORT --no-sandbox --disable-gpu \
  --user-data-dir="$WORK/chrome" about:blank >"$WORK/chrome.log" 2>&1 &
CHROME_PID=$!
trap 'kill $PHP_PID $CHROME_PID 2>/dev/null' EXIT
sleep 4

DIENSTPLAN_URL="http://127.0.0.1:$PHP_PORT/index.php" DIENSTPLAN_TESTDIR="$WORK" CHROME_PORT=$CHROME_PORT \
  DIENSTPLAN_DATA="$WORK/data/plan.json" DIENSTPLAN_USERS="$WORK/data/users.json" \
  python3 -I -u "$HERE/fulltest.py"
RC=$?
echo "Screenshots und Logs: $WORK"
exit $RC
