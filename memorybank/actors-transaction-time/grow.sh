#!/usr/bin/env bash
# grow.sh <count>: adds <count> requests one by one through the API of the trial stack of measure-scale.sh,
# and prints the time of a new request and of its amount at the first two and at every fiftieth.
U=http://localhost:${REG_PORT:-9410}/api/v1; TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
emp=(-H "X-Auth-Request-User: alice" -H "X-Auth-Request-Groups: Employee" -H "Content-Type: application/json")
ja="$TMP/alice"; curl -s -o /dev/null -c "$ja" -b "$ja" "${emp[@]}" "$U/app/notifications"
for i in $(seq "$1"); do
  t1=$(curl -s -c "$ja" -b "$ja" "${emp[@]}" -X POST -d '{}' -o "$TMP/post.json" -w "%{time_total}" "$U/resource/SESSION/1/NewRequest")
  id=$(python3 -c "import json,sys; print(json.load(open(sys.argv[1]))['content']['_id_'])" "$TMP/post.json")
  t2=$(curl -s -c "$ja" -b "$ja" "${emp[@]}" -X PATCH -d '[{"op":"replace","path":"Amount","value":3}]' -o /dev/null -w "%{time_total}" "$U/resource/SESSION/1/NewRequest/$id")
  if [ $((i % 50)) -eq 0 ] || [ "$i" -le 2 ]; then echo "request $i: post=${t1}s amount=${t2}s"; fi
done
