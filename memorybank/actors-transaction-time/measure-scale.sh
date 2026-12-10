#!/usr/bin/env bash
# measure-scale.sh <requests> <with|without> [rules]
#
# Installs the script of gen-scale.py on a trial stack of its own (compose project reg-zz-scale, port
# REG_PORT, default 9410) and times the installation, five new requests, five amounts, five approvals
# and fifteen reads of the notifications. AMP names the compiler binary (default: ampersand on the PATH).
# The stack stays up, for time-conjuncts.py; `measure-scale.sh down` removes it and the project.
set -uo pipefail
R="$(cd "$(dirname "$0")/../.." && pwd)"; HERE="$R/memorybank/actors-transaction-time"
P=zz-scale; AMP=${AMP:-ampersand}; TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
export REG_STACK="reg-$P" REG_PORT=${REG_PORT:-9410} REG_ENV_FILE="$R/test/projects/$P/regression.vars"
C="docker compose -f $R/test/runtime-stack.compose.yaml -p reg-$P"
if [ "${1:-}" = down ]; then $C down -v >/dev/null 2>&1; rm -rf "$R/test/projects/$P"; exit 0; fi
N=$1; V=$2; RULES=${3:-2}
python3 "$HERE/gen-scale.py" "$N" "$V" "$R/test/projects/$P" "$RULES"
$C up -d --build --wait >/dev/null 2>&1
docker exec reg-$P-prototype sh -c 'cd /var/www && composer install --no-interaction --no-progress' >/dev/null 2>&1
"$AMP" proto --no-frontend "$R/test/projects/$P/model/main.adl" --proto-dir "$R/backend" --crud-defaults cRud > "$TMP/compile.txt" 2>&1 \
  || { echo "the script does not compile:"; tail -12 "$TMP/compile.txt"; exit 1; }
docker exec reg-$P-prototype sh -c 'mkdir -p /var/www/html && cp -r /var/www/backend/public/. /var/www/html/'
U=http://localhost:$REG_PORT/api/v1
t=$(curl -sS -o "$TMP/install.json" -w '%{time_total}' "$U/admin/installer?ignoreInvariantRules=true")
echo "requests=$N rules=$RULES $V install=${t}s"
emp=(-H "X-Auth-Request-User: alice" -H "X-Auth-Request-Groups: Employee" -H "Content-Type: application/json")
app=(-H "X-Auth-Request-User: bob" -H "X-Auth-Request-Groups: Approver" -H "Content-Type: application/json")
ja="$TMP/alice"; jb="$TMP/bob"
curl -s -o /dev/null -c "$ja" -b "$ja" "${emp[@]}" "$U/app/notifications"
curl -s -o /dev/null -c "$jb" -b "$jb" "${app[@]}" "$U/app/notifications"
for i in 1 2 3 4 5; do
  curl -s -c "$ja" -b "$ja" "${emp[@]}" -X POST -d '{}' -o "$TMP/post.json" -w "post=%{time_total}s " "$U/resource/SESSION/1/NewRequest"
  id=$(python3 -c "import json,sys; print(json.load(open(sys.argv[1]))['content']['_id_'])" "$TMP/post.json")
  curl -s -c "$ja" -b "$ja" "${emp[@]}" -X PATCH -d '[{"op":"replace","path":"Amount","value":3}]' -o /dev/null -w "amount=%{time_total}s " "$U/resource/SESSION/1/NewRequest/$id"
  curl -s -c "$jb" -b "$jb" "${app[@]}" -X PATCH -d '[{"op":"replace","path":"Done1","value":true}]' -o /dev/null -w "approve=%{time_total}s\n" "$U/resource/SESSION/1/Approve/r$i"
done
for i in $(seq 15); do curl -s -o /dev/null -c "$jb" -b "$jb" "${app[@]}" -w '%{time_total}\n' "$U/app/notifications"; done | sort -n \
  | awk '{a[NR]=$1} END {printf "notifications median=%.0f ms max=%.0f ms\n", a[8]*1000, a[NR]*1000}'
curl -s -c "$jb" -b "$jb" "${app[@]}" "$U/app/notifications" \
  | python3 -c "import sys,json; d=json.load(sys.stdin); print('signals of the approver:', sum(len(s.get('violations',[])) for s in d.get('signals',[])))"
