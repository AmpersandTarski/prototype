#!/usr/bin/env bash
#
# Build and run a system of contexts from what `ampersand deploy` generates, and nothing else.
#
#   test/multi-context/run-deployment.sh <scenario>
#   test/multi-context/run-deployment.sh all
#
# The runner asks the compiler for the deployment of the scenario (a compose file, a Dockerfile
# per database and per front-end, and the rights of the database users), builds the images, starts
# the stack, installs the applications with the generated install.sh, and checks that every
# application answers and has its database, and that every front-end serves its interfaces and
# passes the API on to its back-end in one session.
#
# The generated Dockerfiles compile the scripts inside the image, so the framework image has to
# contain a compiler that knows systems of contexts and front-ends (Ampersand 6). Build one with:
#
#   docker buildx build --platform linux/amd64 --load -t ampersandtarski/prototype-framework:local <this repository>
#
# FRAMEWORK_IMAGE names the framework image (default: ampersandtarski/prototype-framework:local).
# AMPERSAND names the compiler on this machine that writes the deployment (default: ampersand).
# KEEP=1 leaves the stack running.
#
# A scenario can add checks of its own in deployment-checks.sh, a shell fragment that the runner
# reads after its own checks. It can use `expect`, `port_of <service>` and `bundle <front-end>`,
# which prints the JavaScript of a front-end.
set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
AMPERSAND="${AMPERSAND:-ampersand}"
export FRAMEWORK_IMAGE="${FRAMEWORK_IMAGE:-ampersandtarski/prototype-framework:local}"
name="${1:?give the name of a scenario, or all}"

if [ "$name" = "all" ]; then
  verdict=0
  for d in "$HERE"/scenarios/*/; do
    "$0" "$(basename "$d")" || verdict=1
  done
  exit "$verdict"
fi

dir="$HERE/scenarios/$name"
out="$dir/.deploy"
stack="mcdeploy-$name"
failures=0

log() { printf '%s\n' "$*"; }
expect() {
  if [ "$2" = "$3" ]; then log "  ok    $1"
  else log "  FAIL  $1"; log "        expected: $2"; log "        actual:   $3"; failures=$((failures + 1)); fi
}

rm -rf "$out"
"$AMPERSAND" deploy "$dir/main.adl" --output-dir "$out" >/dev/null 2>&1 || { log "ampersand deploy failed"; exit 1; }
compose() { docker compose -f "$out/compose.yaml" -p "$stack" "$@"; }

# Ports of its own, so that the stack does not collide with another stack on this machine.
# The generated compose file and install.sh take them from the environment:
# <DATABASE>_PORT for the application of a database, <FRONT-END>_PORT for a front-end.
base_port="${MC_DEPLOY_BASE_PORT:-9600}"
i=0
while read -r variable; do
  export "${variable%_DBNAME}_PORT=$((base_port + i))"
  i=$((i + 1))
done < <(jq -r '.contexts[].databaseVariable' "$out/system.json")
while read -r service; do
  export "$(printf '%s' "$service" | tr '[:lower:]' '[:upper:]')_PORT=$((base_port + i))"
  i=$((i + 1))
done < <(jq -r '(.frontends // [])[].service' "$out/system.json")
port_of() {
  jq -r --arg s "$1" --argjson base "$base_port" \
    '((.contexts | map(.service)) + ((.frontends // []) | map(.service))) | index($s) + $base' "$out/system.json"
}
# The JavaScript of a front-end: the scripts that its index.html loads.
bundle() {
  local port; port="$(port_of "$1")"
  curl -s "http://localhost:$port/" | grep -o 'src="[^"]*\.js"' | sed 's/^src="//; s/"$//' |
    while read -r js; do curl -s "http://localhost:$port/$js"; done
}

log "== $name: build the images of $(jq -r '[.contexts[].service, (.frontends // [])[].service] | join(", ")' "$out/system.json")"
if ! compose build >"$out/build.txt" 2>&1; then
  log "  the images did not build:"; tail -30 "$out/build.txt" | sed 's/^/    /'; exit 1
fi
compose up -d --wait >"$out/up.txt" 2>&1 || { log "  the stack did not start:"; tail -20 "$out/up.txt" | sed 's/^/    /'; compose down -v >/dev/null 2>&1; exit 1; }

if ! (cd "$out" && bash ./install.sh) >"$out/install.txt" 2>&1; then
  log "  FAIL  install.sh"; sed 's/^/        /' "$out/install.txt" | tail -20; failures=$((failures + 1))
else
  log "  ok    install.sh installed: $(grep -c '^Installing' "$out/install.txt") applications"
fi

while IFS=$'\t' read -r service database; do
  port="$(port_of "$service")"
  answer="$(curl -sS "http://localhost:$port/api/v1/admin/ruleengine/evaluate/all" | jq -r 'if .invariants == [] then "no invariant violated" else "invariants violated" end' 2>&1)"
  # A scenario can say that an application starts with violated invariants (deployment-expectations.tsv).
  # That is the case for the desired system of a migration, until the moment of completion.
  expected="$(awk -F'\t' -v s="$service" '$1 == s { print $2 }' "$dir/deployment-expectations.tsv" 2>/dev/null)"
  expect "the application of $service answers" "${expected:-no invariant violated}" "$answer"
  tables="$(compose exec -T db mariadb -uroot -pampersand -N -B -e "SELECT COUNT(*) > 0 FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$database'" 2>/dev/null </dev/null)"
  expect "$service has the database $database" "1" "$tables"
  page="$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$port/")"
  expect "the frontend of $service is served" "200" "$page"
done < <(jq -r '.contexts[] | [.service, .defaultDatabase] | @tsv' "$out/system.json")

# A front-end serves its interfaces and passes the API on to its back-end, under one origin,
# so the session cookie that the back-end sets holds for the next request through the front-end.
while IFS=$'\t' read -r service backend; do
  port="$(port_of "$service")"
  page="$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$port/")"
  expect "the front-end $service is served" "200" "$page"
  route="$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$port/some/route/of/the/application")"
  expect "the front-end $service answers a route of the application with its index" "200" "$route"
  jar="$out/cookies-$service.txt"
  first="$(curl -s -c "$jar" -b "$jar" "http://localhost:$port/api/v1/app/navbar" | jq -r '.session.id' 2>/dev/null)"
  second="$(curl -s -c "$jar" -b "$jar" "http://localhost:$port/api/v1/app/navbar" | jq -r '.session.id' 2>/dev/null)"
  expect "the front-end $service passes the API on to $backend" "yes" "$([ -n "$first" ] && [ "$first" != "null" ] && echo yes || echo no)"
  expect "the front-end $service keeps one session over two requests" "$first" "$second"
done < <(jq -r '(.frontends // [])[] | [.service, .backend] | @tsv' "$out/system.json")

if [ -f "$dir/deployment-checks.sh" ]; then
  # shellcheck source=/dev/null
  . "$dir/deployment-checks.sh"
fi

if [ "${KEEP:-}" = "1" ]; then
  log "  stack $stack keeps running; files in $out"
else
  compose down -v >/dev/null 2>&1
  rm -rf "$out"
fi
[ "$failures" -eq 0 ]
