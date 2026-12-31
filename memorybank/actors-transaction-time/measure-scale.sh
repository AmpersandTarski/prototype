#!/usr/bin/env bash
# measure-scale.sh <requests> <plain|halfsignal> [steps]
#
# Installs the script of gen-scale.py on a trial stack of its own (compose project reg-zz-scale, port
# REG_PORT, default 9410) and times, for four sessions behind the door, the reads of the notifications and
# three transactions. The sessions are alice (Employee), bob (Approver), vic (Visitor, a role that maintains
# nothing) and an anonymous session. Every session reads its notifications three times before the timing.
# It times seven new requests and seven amounts by alice, seven approvals by bob, and 31 reads of the
# notifications per session; it prints the median, the 10th and the 90th percentile in ms, and the number of
# violations in the signals of each session. AMP names the compiler binary (default: ampersand on the PATH).
# The stack stays up, for time-conjuncts.py; `measure-scale.sh down` removes it and the project.
set -uo pipefail
R="$(cd "$(dirname "$0")/../.." && pwd)"; HERE="$R/memorybank/actors-transaction-time"
P=zz-scale; AMP=${AMP:-ampersand}; TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
export REG_STACK="reg-$P" REG_PORT=${REG_PORT:-9410} REG_ENV_FILE="$R/test/projects/$P/regression.vars"
C="docker compose -f $R/test/runtime-stack.compose.yaml -p reg-$P"
if [ "${1:-}" = down ]; then $C down -v >/dev/null 2>&1; rm -rf "$R/test/projects/$P"; exit 0; fi
N=$1; V=$2; STEPS=${3:-2}
python3 "$HERE/gen-scale.py" "$N" "$V" "$R/test/projects/$P" "$STEPS" || exit 1
$C up -d --build --wait >/dev/null 2>&1
docker exec reg-$P-prototype sh -c 'cd /var/www && composer install --no-interaction --no-progress' >/dev/null 2>&1
"$AMP" proto --no-frontend "$R/test/projects/$P/model/main.adl" --proto-dir "$R/backend" --crud-defaults cRud > "$TMP/compile.txt" 2>&1 \
  || { echo "the script does not compile:"; tail -12 "$TMP/compile.txt"; exit 1; }
docker exec reg-$P-prototype sh -c 'mkdir -p /var/www/html && cp -r /var/www/backend/public/. /var/www/html/'
U=http://localhost:$REG_PORT/api/v1
t=$(curl -sS -o "$TMP/install.json" -w '%{time_total}' "$U/admin/installer?ignoreInvariantRules=true")
echo "requests=$N steps=$STEPS $V compiler=$("$AMP" --version | head -1 | cut -c1-60) install=${t}s"

H=(-H "Content-Type: application/json")
hdr() { case $1 in
  alice) echo "X-Auth-Request-User: alice|X-Auth-Request-Groups: Employee" ;;
  bob) echo "X-Auth-Request-User: bob|X-Auth-Request-Groups: Approver" ;;
  vic) echo "X-Auth-Request-User: vic|X-Auth-Request-Groups: Visitor" ;;
  anon) echo "" ;;
esac; }
# call <who> <curl arguments...>: a request in the session of <who>, with its cookie jar
call() {
  local who=$1; shift
  local args=(-s -c "$TMP/$who" -b "$TMP/$who" "${H[@]}")
  local h=(); IFS='|' read -ra h <<< "$(hdr "$who")"
  for x in ${h[@]+"${h[@]}"}; do [ -n "$x" ] && args+=(-H "$x"); done
  curl "${args[@]}" "$@"
}
stats() { sort -n | awk -v name="$1" '{a[NR]=$1*1000} END {printf "%s median=%.0f p10=%.0f p90=%.0f ms (n=%d)\n", name, a[int((NR+1)/2)], a[int(NR*0.1)+1], a[int(NR*0.9)], NR}'; }

for who in alice bob vic anon; do for i in 1 2 3; do call $who -o /dev/null "$U/app/notifications"; done; done
aliceId=$(printf alice | shasum -a 256 | cut -c1-32)
body='{}'; [ "$V" = halfsignal ] && body="{\"Owner\":\"$aliceId\"}"
: > "$TMP/post"; : > "$TMP/amount"; : > "$TMP/approve"
for i in 1 2 3 4 5 6 7; do
  call alice -X POST -d "$body" -o "$TMP/post.json" -w '%{time_total}\n' "$U/resource/SESSION/1/NewRequest" >> "$TMP/post"
  id=$(python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print(d['content']['_id_'] if d.get('isCommitted') else 'REFUSED')" "$TMP/post.json")
  [ "$id" = REFUSED ] && { echo "a new request was refused:"; head -c 400 "$TMP/post.json"; echo; }
  call alice -X PATCH -d '[{"op":"replace","path":"Amount","value":3}]' -o /dev/null -w '%{time_total}\n' "$U/resource/SESSION/1/NewRequest/$id" >> "$TMP/amount"
  call bob -X PATCH -d '[{"op":"replace","path":"Done1","value":true}]' -o /dev/null -w '%{time_total}\n' "$U/resource/SESSION/1/Approve/r$i" >> "$TMP/approve"
done
stats "new request" < "$TMP/post"; stats "amount" < "$TMP/amount"; stats "approval" < "$TMP/approve"
for who in bob alice vic anon; do
  for i in $(seq 31); do call $who -o /dev/null -w '%{time_total}\n' "$U/app/notifications"; done | stats "notifications $who"
  call $who "$U/app/notifications" \
    | python3 -c "import sys,json; d=json.load(sys.stdin); print('  signals of $who:', sum(len(s.get('violations',[])) for s in d.get('signals',[])), 'in', len(d.get('signals',[])), 'rules')"
done
