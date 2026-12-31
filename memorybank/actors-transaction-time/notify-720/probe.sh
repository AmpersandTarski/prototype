#!/usr/bin/env bash
# probe.sh <door|nodoor>
# Compiles notify-720/model with the compiler AMP into this working copy, installs it on a stack of its own
# (compose project reg-zz-n720, port 9420), runs probe.mjs against it, and removes the stack.
# The framework is whatever this working copy holds, so the measurement names its commit and whether it is dirty.
set -uo pipefail
R="$(cd "$(dirname "$0")/../../.." && pwd)"; HERE="$R/memorybank/actors-transaction-time/notify-720"
MODE=$1; AMP=${AMP:-ampersand}; TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
export REG_STACK=reg-zz-n720 REG_PORT=9420
if [ "$MODE" = door ]; then echo "AMPERSAND_DOOR=proxy" > "$TMP/vars"; else : > "$TMP/vars"; fi
export REG_ENV_FILE="$TMP/vars"
C="docker compose -f $R/test/runtime-stack.compose.yaml -p reg-zz-n720"
echo "mode=$MODE compiler=$("$AMP" --version | head -1 | cut -c1-60) framework=$(git -C "$R" log --oneline -1 | cut -c1-9) dirty=$(git -C "$R" status --short backend/src | wc -l | tr -d ' ')"
"$AMP" proto --no-frontend "$HERE/model/main.adl" --proto-dir "$R/backend" --crud-defaults cRud > "$TMP/compile.txt" 2>&1 \
  || { echo "the script does not compile:"; tail -12 "$TMP/compile.txt"; exit 1; }
$C up -d --build --force-recreate --wait >/dev/null 2>&1 || { echo "the stack does not start"; exit 1; }
docker exec reg-zz-n720-prototype sh -c 'cd /var/www && composer install --no-interaction --no-progress' >/dev/null 2>&1
docker exec reg-zz-n720-prototype sh -c 'mkdir -p /var/www/html && cp -r /var/www/backend/public/. /var/www/html/'
U=http://localhost:9420/api/v1
echo "install: $(curl -sS -o "$TMP/install.json" -w 'HTTP %{http_code} %{time_total}s' "$U/admin/installer?ignoreInvariantRules=true")"
PROTOTYPE_URL=http://localhost:9420 PROBE_MODE=$MODE PROBE_DB=reg-zz-n720-db node "$HERE/probe.mjs"
$C down -v >/dev/null 2>&1
